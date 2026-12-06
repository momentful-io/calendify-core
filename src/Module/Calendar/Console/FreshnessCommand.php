<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\PreparationMaintenanceInterface as PreparationMaintenance;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Privileged local adapter; no HTTP maintenance operation or scheduler is installed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:freshness', description: 'Inspect configured freshness and explicitly verify or rebuild a calendar preparation')]
final class FreshnessCommand extends Command
{
    public function __construct(
        private readonly PreparationMaintenance $maintenance,
        private readonly LoggerInterface $logger,
        private readonly ReadLimits $readLimits = new ReadLimits(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'operation',
            InputArgument::OPTIONAL,
            'status, begin, resume, check/verify, rebuild, repair, scan or search',
            'status',
        );
        $this->addArgument('value', InputArgument::OPTIONAL, 'Calendar public reference');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Inclusive DATE for verification');
        $this->addOption(
            'until',
            null,
            InputOption::VALUE_REQUIRED,
            sprintf('Exclusive DATE, at most %d days (read_limits.max_window_days)', $this->readLimits->maxWindowDays),
        );
        $this->addOption('timezone', null, InputOption::VALUE_REQUIRED, 'IANA viewing timezone', 'UTC');
        $this->addOption(
            'account',
            null,
            InputOption::VALUE_REQUIRED,
            'Optional current account assertion; privileged audit still includes private descendants',
        );
        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Scan roots (1..100) or search publications (1..500) per batch',
            '1',
        );
        $this->addOption(
            'after',
            null,
            InputOption::VALUE_REQUIRED,
            'Scan: resume root UUID from the previous receipt',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->perform($input);
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR));

            return false === ($result['complete'] ?? true) || false === ($result['clean'] ?? true) ? self::FAILURE
                : self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"freshness.invalid_input"}');

            return self::INVALID;
        } catch (Throwable $failure) {
            $this->logger->warning('freshness.operation_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"freshness.operation_failed"}');

            return self::FAILURE;
        }
    }

    /** @return array<string, mixed> */
    private function perform(InputInterface $input): array
    {
        $operation = $input->getArgument('operation');
        $value = $input->getArgument('value');

        return match ($operation) {
            'status', 'begin', 'resume' => $this->control($operation, $value),
            'check', 'verify', 'rebuild', 'repair' => $this->reconcile(
                'verify' === $operation ? MaintenanceAction::Check : MaintenanceAction::from($operation),
                $value,
                $input,
            ),
            'scan' => $this->scan($value, $input),
            'search' => $this->search($value, $input),
            default => throw new InvalidInput('freshness.invalid_input'),
        };
    }

    /** @return array<string, mixed> */
    private function control(string $operation, mixed $value): array
    {
        if ('begin' !== $operation) {
            if (null !== $value) {
                throw new InvalidInput('freshness.invalid_input');
            }

            if ('resume' === $operation) {
                $this->maintenance->resume();

                return ['status' => 'maintenance_resumed'];
            }

            return $this->maintenance->status();
        }
        if (null !== $value && !\is_string($value)) {
            throw new InvalidInput('freshness.invalid_input');
        }
        $this->maintenance->begin(null === $value ? null : Identity::fromString($value));

        return ['status' => 'maintenance_started'];
    }

    /** @return array<string, mixed> */
    private function reconcile(MaintenanceAction $action, mixed $value, InputInterface $input): array
    {
        $account = $input->getOption('account');
        if (!\is_string($value) || (null !== $account && !\is_string($account))) {
            throw new InvalidInput('freshness.invalid_input');
        }

        return $this->maintenance->execute(
            $action,
            Identity::fromString($value),
            $this->query($input),
            actor: $this->maintenance->principal(null === $account ? null : Identity::fromString($account)),
        );
    }

    private function query(InputInterface $input): OccurrenceQuery
    {
        $from = $input->getOption('from');
        $until = $input->getOption('until');
        $zone = $input->getOption('timezone');
        if (!\is_string($from) || !\is_string($until) || !\is_string($zone)) {
            throw new InvalidInput('freshness.invalid_input');
        }

        return new OccurrenceQuery($from, $until, $zone);
    }

    /** @return array<string,mixed> */
    private function scan(mixed $value, InputInterface $input): array
    {
        $after = $input->getOption('after');
        $limit = $input->getOption('limit');
        if (!\is_string($value) || (null !== $after && !\is_string($after)) || !\is_string($limit)
            || !preg_match(
                '/\A[1-9][0-9]{0,2}\z/',
                $limit,
            )) {
            throw new InvalidInput('freshness.invalid_input');
        }
        $action = MaintenanceAction::tryFrom($value) ?? throw new InvalidInput('freshness.invalid_input');

        return $this->maintenance->sweep(
            $action,
            $this->query($input),
            (int) $limit,
            null === $after ? null : Identity::fromString($after),
        );
    }

    /** @return array<string,mixed> */
    private function search(mixed $value, InputInterface $input): array
    {
        $after = $input->getOption('after');
        $limit = $input->getOption('limit');
        if (!\is_string($value) || (null !== $after && !\is_string($after)) || !\is_string($limit)
            || !preg_match(
                '/\A[1-9][0-9]{0,2}\z/',
                $limit,
            )) {
            throw new InvalidInput('freshness.invalid_input');
        }

        return $this->maintenance->searchDocuments(
            MaintenanceAction::tryFrom($value) ?? throw new InvalidInput('freshness.invalid_input'),
            (int) $limit,
            null === $after ? null : Identity::fromString($after),
        );
    }
}

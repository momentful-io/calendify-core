<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\DataRetentionInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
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

/** Explicit operator activation/cleanup; no credentials or audit bodies are printed. */
#[AsCommand(name: 'calendify:retention', description: 'Show retention windows or purge expired proofs/offers')]
final class DataRetentionCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly DataRetentionInterface $retention,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'operation',
            InputArgument::OPTIONAL,
            'show, purge-provider-proofs or purge-ownership-offers',
            'show',
        );
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current administrator UUID; trusted local operator only',
        );
        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Proof/offer batch1..10000; repeat while complete=false',
            '1000',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $id = $input->getOption('administrator');
            if (!\is_string($id)) {
                throw new InvalidInput('retention.invalid_input');
            }
            $actor = $this->installation->existingAdministrator(Identity::fromString($id));
            if ('show' === $input->getArgument('operation')) {
                $policy = $this->retention->policy();
                $result = ['auditDays' => $policy->auditDays, 'backupDays' => $policy->backupDays];
            } elseif (\in_array(
                $input->getArgument('operation'),
                ['purge-provider-proofs', 'purge-ownership-offers'],
                true,
            )) {
                $limit = $this->limit($input);
                $result = match ($input->getArgument('operation')) {
                    'purge-provider-proofs' => $this->retention->purgeProviderProofs($actor, $limit),
                    'purge-ownership-offers' => $this->retention->purgeOwnershipOffers($actor, $limit),
                };
            } else {
                throw new InvalidInput('retention.invalid_input');
            }
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return false === ($result['complete'] ?? true) ? self::FAILURE : self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"retention.invalid_input"}');

            return self::INVALID;
        } catch (Throwable $failure) {
            $this->logger->warning('retention.operation_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"retention.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function limit(InputInterface $input): int
    {
        $limit = $input->getOption('limit');
        if (!\is_string($limit) || !preg_match('/\A[1-9][0-9]{0,4}\z/', $limit)) {
            throw new InvalidInput('retention.invalid_input');
        }

        return (int) $limit;
    }
}

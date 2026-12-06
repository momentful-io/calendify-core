<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Operations\ModerationInspectionInterface;
use Calendify\Core\Api\Operations\ModerationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Console\OperatorErrors;
use DomainException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Trusted local adapter; Core independently rechecks each action and never grants private read here.
 * Three public Core operations plus identity, logging and native Console protocol types are explicit at this boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:moderation', description: 'Inspect status, moderate access or choose editorial discovery eligibility through current Core policy')]
final class ModerationCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly ModerationInterface $moderation,
        private readonly ModerationInspectionInterface $queries,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'status, hold, release, feature or unfeature');
        $this->addArgument('id', InputArgument::REQUIRED, 'Target publication public UUID');
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current administrator UUID; trusted local operator only',
        );
        $this->addOption(
            'expected-version',
            null,
            InputOption::VALUE_REQUIRED,
            'Current target version required for every change',
        );
        $this->addOption(
            'reason',
            null,
            InputOption::VALUE_REQUIRED,
            'Restricted audit reason required for every change',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $operation = $input->getArgument('operation');
            if (!\in_array($operation, ['status', 'hold', 'release', 'feature', 'unfeature'], true)) {
                throw new InvalidInput('moderation.invalid_input');
            }
            $actor = $this->installation->existingAdministrator(
                Identity::fromString($this->text($input->getOption('administrator'))),
            );
            $id = Identity::fromString($this->text($input->getArgument('id')));
            if ('status' === $operation) {
                $status = $this->queries->status($actor, $id);
                $result = [
                    'id' => (string) $status->id,
                    'state' => $status->state,
                    'moderation_state' => $status->moderationState,
                    'version' => $status->version,
                ];
                if (null !== $status->discoveryEligible) {
                    $result['discovery_eligible'] = $status->discoveryEligible;
                }
            } else {
                $version = $this->text($input->getOption('expected-version'));
                $reason = $this->text($input->getOption('reason'));
                $write = match ($operation) {
                    'hold' => $this->moderation->hold($actor, $id, $version, $reason),
                    'release' => $this->moderation->release($actor, $id, $version, $reason),
                    default => $this->moderation->setDiscoveryEligibility(
                        $actor,
                        $id,
                        $version,
                        'feature' === $operation,
                        $reason,
                    ),
                };
                $result = ['id' => (string) $write->id, 'version' => $write->version, 'warnings' => $write->warnings];
            }
            $output->writeln(
                json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"moderation.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $output->writeln(
                json_encode(['code' => OperatorErrors::code($failure, 'moderation.operation_refused')],
                    \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('moderation.command_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"moderation.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new InvalidInput('moderation.invalid_input');
    }
}

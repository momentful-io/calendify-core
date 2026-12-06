<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Console;

use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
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

/** Ordinary publication field edit; administrator identity never replaces type-specific grants.
 * Three public operations plus identity/logger and the Console boundary are explicit dependencies.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:publication:audience', description: 'Change authored visibility through normal Core rights while preserving lifecycle and moderation')]
final class PublicationAudienceCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly CalendifyApi $api,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Target publication public UUID');
        $this->addArgument('visibility', InputArgument::REQUIRED, 'private, registered or public');
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current local administrator UUID; ordinary resource grants are also required',
        );
        $this->addOption('expected-version', null, InputOption::VALUE_REQUIRED, 'Current publication version');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $visibility = $this->text($input->getArgument('visibility'));
            if (!\in_array($visibility, ['private', 'registered', 'public'], true)) {
                throw new InvalidInput('publication.invalid_state');
            }
            $actor = $this->installation->existingAdministrator(
                Identity::fromString($this->text($input->getOption('administrator'))),
            );
            $id = Identity::fromString($this->text($input->getArgument('id')));
            $version = $this->text($input->getOption('expected-version'));
            // Resolve the aggregate using write metadata, including for a blind manager.
            $entry = true;
            try {
                $this->api->entries->currentVersion($actor, $id);
            } catch (DomainException $failure) {
                if (!$failure instanceof Failure || 'resource.not_found' !== $failure->publicCode()) {
                    throw $failure;
                }
                $entry = false;
            }
            $write = $entry
                ? $this->api->entries->update(
                    $actor,
                    $id,
                    $version,
                    EntryPatch::in('en')->withVisibility($visibility),
                )
                : $this->api->collections->update(
                    $actor,
                    $id,
                    $version,
                    CollectionPatch::in('en')->withVisibility($visibility),
                );
            $output->writeln(
                json_encode(['id' => (string) $write->id, 'version' => $write->version, 'warnings' => $write->warnings],
                    \JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"publication.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $output->writeln(
                json_encode(['code' => OperatorErrors::code($failure, 'publication.operation_refused')],
                    \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('publication.audience_command_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"publication.operation_refused"}');

            return self::FAILURE;
        }
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new InvalidInput('publication.invalid_input');
    }
}

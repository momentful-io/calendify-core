<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Operations\MediaMaintenanceInterface;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'calendify:media:purge', description: 'Finish previously authorized pending original deletions')]
final class MediaPurgeCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly MediaMaintenanceInterface $media,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('administrator', null, InputOption::VALUE_REQUIRED, 'Current global administrator UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Batch size, 1..1000', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $administrator = $input->getOption('administrator');
            $limit = $input->getOption('limit');
            if (!is_string($administrator) || !is_string($limit) || !preg_match('/\A[1-9][0-9]{0,3}\z/', $limit)
                || (int) $limit > 1000) {
                throw new InvalidInput();
            }
            $actor = $this->installation->existingAdministrator(Identity::fromString($administrator));
            $output->writeln(
                json_encode(['deleted' => $this->media->purgeDeletions($actor, (int) $limit)], JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"media.invalid_input"}');

            return self::INVALID;
        } catch (Throwable) {
            $output->writeln('{"code":"media.cleanup_failed"}');

            return self::FAILURE;
        }
    }
}

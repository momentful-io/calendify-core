<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\ErasureAdministrationInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'calendify:erasure:maintenance', description: 'Explicit pending file/host cleanup or erasure-log retention maintenance')]
final class ErasureMaintenanceCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly ErasureAdministrationInterface $erasure,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'cleanup or prune-log');
        $this->addOption('administrator', null, InputOption::VALUE_REQUIRED, 'Current global administrator UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Cleanup batch size, 1..1000', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $administrator = $input->getOption('administrator');
            $limit = $input->getOption('limit');
            if (!\is_string($administrator) || !\is_string($limit) || !preg_match('/\A[1-9][0-9]{0,3}\z/D', $limit)
                || (int) $limit > 1000) {
                throw new InvalidInput();
            }
            $actor = $this->installation->existingAdministrator(Identity::fromString($administrator));
            $result = match ($input->getArgument('operation')) {
                'cleanup' => ['complete' => $this->erasure->cleanup($actor, (int) $limit)],
                'prune-log' => ['retained' => $this->erasure->pruneLog($actor)],
                default => throw new InvalidInput(),
            };
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"erasure.invalid_input"}');

            return self::INVALID;
        } catch (Throwable) {
            $output->writeln('{"code":"erasure.maintenance_failed"}');

            return self::FAILURE;
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\TimeDataUpgradeInterface as TimeDataUpgrade;
use Calendify\Core\Module\Operations\Setup\TimeUpgradeFailure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Privileged local, resumable operation; never exposed through HTTP. */
#[AsCommand(name: 'calendify:time-data', description: 'Inspect, start or resume an explicit fail-closed time-data transition')]
final class TimeDataCommand extends Command
{
    public function __construct(private readonly TimeDataUpgrade $upgrade, private readonly LoggerInterface $logger)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'status, start, resume or explicit restart', 'status');
        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Resume: maximum authored rules per batch,1..500',
            '100',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$operation, $limit] = $this->arguments($input);
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"time_data.invalid_input"}');

            return self::INVALID;
        }
        try {
            $result = match ($operation) {
                'status' => $this->upgrade->status(),
                'start' => $this->upgrade->start(),
                'restart' => $this->upgrade->start(true),
                'resume' => $this->upgrade->advance($limit),
            };
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR));

            return $result['complete'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('time_data.operation_failed', ['failure_class' => $failure::class]);
            $output->writeln(
                json_encode(['code' => TimeUpgradeFailure::code($failure), 'complete' => false], \JSON_THROW_ON_ERROR),
            );

            return self::FAILURE;
        }
    }

    /** @return array{'status'|'start'|'resume'|'restart',int} */
    private function arguments(InputInterface $input): array
    {
        $operation = $input->getArgument('operation');
        $limit = $input->getOption('limit');
        if (!\in_array($operation, ['status', 'start', 'resume', 'restart'], true)
            || !\is_string($limit)
            || !preg_match('/\A[1-9][0-9]{0,2}\z/', $limit)
            || (int) $limit > 500) {
            throw new InvalidInput('time.invalid_upgrade_input');
        }

        return [$operation, (int) $limit];
    }
}

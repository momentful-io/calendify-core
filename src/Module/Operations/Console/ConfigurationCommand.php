<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Operations\SystemConfigurationInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Trusted local operator inspection, available before SQL/accounts serve. No arbitrary config dump or write. */
#[AsCommand(name: 'calendify:configuration', description: 'Show or validate recognized effective installation policy without secrets or external I/O')]
final class ConfigurationCommand extends Command
{
    public function __construct(
        private readonly SystemConfigurationInterface $configuration,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'operation',
            InputArgument::OPTIONAL,
            'show or validate; policy values only, not deployment health',
            'show',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!\in_array($input->getArgument('operation'), ['show', 'validate'], true)) {
            $output->writeln('{"code":"configuration.invalid_operation"}');

            return self::INVALID;
        }
        try {
            $policy = $this->configuration->inspect();
            $result = 'show' === $input->getArgument('operation')
                ? $policy
                : [
                    'status' => 'configuration.valid',
                    'scope' => 'recognized_effective_policy',
                    'schema' => $policy['schema'],
                ];
            $output->writeln(
                json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return self::SUCCESS;
        } catch (Throwable $failure) {
            $this->logger->warning('configuration.inspection_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"configuration.inspection_failed"}');

            return self::FAILURE;
        }
    }
}

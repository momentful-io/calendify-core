<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\DiagnosticsInterface;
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

#[AsCommand(name: 'calendify:log', description: 'Inspect redacted security/activity files or explicitly prune expired day files', aliases: ['calendify:log:show'])]
final class LogCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly DiagnosticsInterface $diagnostics,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::OPTIONAL, 'show or prune', 'show');
        $this->addOption('administrator', null, InputOption::VALUE_REQUIRED, 'Current global administrator UUID');
        $this->addOption('channel', null, InputOption::VALUE_REQUIRED, 'security or activity; omit for both');
        $this->addOption('action', null, InputOption::VALUE_REQUIRED, 'Exact machine event code');
        $this->addOption('result', null, InputOption::VALUE_REQUIRED, 'Exact result code');
        $this->addOption('before', null, InputOption::VALUE_REQUIRED, 'Continue before the last returned event UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Result count, 1..1000', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $administrator = $input->getOption('administrator');
            if (!\is_string($administrator)) {
                throw new InvalidInput();
            }
            $actor = $this->installation->existingAdministrator(Identity::fromString($administrator));
            if ('prune' === $input->getArgument('operation')) {
                $result = ['deletedFiles' => $this->diagnostics->pruneLogs($actor)];
            } elseif ('show' === $input->getArgument('operation')) {
                $result = $this->show($input, $actor);
            } else {
                throw new InvalidInput();
            }
            $output->writeln(json_encode($result, \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"log.invalid_input"}');

            return self::INVALID;
        } catch (Throwable) {
            $output->writeln('{"code":"log.operation_failed"}');

            return self::FAILURE;
        }
    }

    /** Validate paging input and invoke current redacted log inspection.
     * @return array<string,mixed>
     */
    private function show(InputInterface $input, AuthenticatedAccount $actor): array
    {
        $limit = $input->getOption('limit');
        if (!\is_string($limit) || !preg_match('/\A[1-9][0-9]{0,3}\z/D', $limit) || (int) $limit > 1000) {
            throw new InvalidInput();
        }
        $before = $this->option($input, 'before');

        return $this->diagnostics->logs(
            $actor,
            null === $before ? null : Identity::fromString($before),
            (int) $limit,
            $this->option($input, 'action'),
            $this->option($input, 'result'),
            $this->option($input, 'channel'),
        );
    }

    private function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        if (null !== $value && !\is_string($value)) {
            throw new InvalidInput();
        }

        return $value;
    }
}

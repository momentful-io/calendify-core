<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Console;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\DiagnosticsInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Console\OperatorErrors;
use Calendify\Core\Shared\Log\OperationalRecords;
use DomainException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Trusted local diagnostics; projections and current account policy remain in Core.
 * The two public operations plus identity/logger and Console boundary types are explicit dependencies.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsCommand(name: 'calendify:diagnostics', description: 'Inspect serving health, file logs, current statistics or sanitized operator errors')]
final class DiagnosticsCommand extends Command
{
    public function __construct(
        private readonly InstallationInterface $installation,
        private readonly DiagnosticsInterface $diagnostics,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'health, logs, statistics or errors');
        $this->addOption(
            'administrator',
            null,
            InputOption::VALUE_REQUIRED,
            'Current global administrator UUID; logs/statistics/errors only',
        );
        $this->addOption(
            'file',
            null,
            InputOption::VALUE_REQUIRED,
            'Operator-selected local sanitized Symfony/PHP text log; errors only',
        );
        $this->addOption(
            'after',
            null,
            InputOption::VALUE_REQUIRED,
            'Continue logs after the last returned public UUID',
        );
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Log page size,1..1000', '100');
        $this->addOption('action', null, InputOption::VALUE_REQUIRED, 'Exact log action code');
        $this->addOption('result', null, InputOption::VALUE_REQUIRED, 'Exact log result code');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->inspect($input);
            $output->writeln(
                json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return 'health' === $input->getArgument('operation') && 'ready' !== $result['status'] ? self::FAILURE
                : self::SUCCESS;
        } catch (InvalidArgumentException) {
            $output->writeln('{"code":"diagnostics.invalid_input"}');

            return self::INVALID;
        } catch (DomainException $failure) {
            $code = \in_array(
                $failure->getMessage(),
                ['diagnostics.cursor_expired', 'diagnostics.log_unavailable'],
                true,
            ) ? $failure->getMessage() : OperatorErrors::code($failure, 'diagnostics.refused');
            $output->writeln(json_encode(['code' => $code], \JSON_THROW_ON_ERROR));

            return self::FAILURE;
        } catch (Throwable $failure) {
            $this->logger->warning('diagnostics.inspection_failed', ['failure_class' => $failure::class]);
            $output->writeln('{"code":"diagnostics.unavailable"}');

            return self::FAILURE;
        }
    }

    /** @return array<string,mixed> */
    private function inspect(InputInterface $input): array
    {
        $operation = $input->getArgument('operation');
        if (!\in_array($operation, ['health', 'logs', 'statistics', 'errors'], true)) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
        $this->validateOptions($input, $operation);
        if ('health' === $operation) {
            return $this->diagnostics->health();
        }
        $actor = $this->installation->existingAdministrator(
            Identity::fromString($this->text($input->getOption('administrator'))),
        );

        return match ($operation) {
            'statistics' => $this->diagnostics->statistics($actor),
            'errors' => $this->errors($input, $actor),
            default => $this->logs($input, $actor),
        };
    }

    private function validateOptions(InputInterface $input, string $operation): void
    {
        foreach (
            [
                'after' => ['logs'],
                'action' => ['logs'],
                'result' => ['logs'],
                'file' => ['errors'],
            ] as $name => $allowed
        ) {
            if (null !== $input->getOption($name) && !\in_array($operation, $allowed, true)) {
                throw new InvalidInput('diagnostics.invalid_input');
            }
        }
        if (!\in_array($operation, ['logs', 'errors'], true) && '100' !== $input->getOption('limit')) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
        if ('health' === $operation && null !== $input->getOption('administrator')) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
    }

    private function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new InvalidInput('diagnostics.invalid_input');
    }

    /** @return array<string,mixed> */
    private function errors(InputInterface $input, AuthenticatedAccount $actor): array
    {
        $limit = $this->limit($input);
        [$tail, $truncated] = $this->logTail($this->text($input->getOption('file')));

        return $this->diagnostics->errors($actor, $tail, $limit) + [
            'scope' => 'sanitized_symfony_text_tail',
            'inputBytes' => \strlen($tail),
            'tailTruncated' => $truncated,
        ];
    }

    private function limit(InputInterface $input): int
    {
        $limit = $this->text($input->getOption('limit'));
        if (!preg_match('/\A[1-9][0-9]{0,3}\z/D', $limit) || (int) $limit > 1000) {
            throw new InvalidInput('diagnostics.invalid_input');
        }

        return (int) $limit;
    }

    /** @return array{string,bool} */
    private function logTail(#[SensitiveParameter] string $path): array
    {
        [$stream, $size] = $this->openLog($path);
        try {
            $offset = max(0, $size - OperationalRecords::MAX_BYTES);
            if (0 !== fseek($stream, $offset)) {
                throw new OperationFailed('diagnostics.log_unavailable');
            }
            if ($offset > 0) {
                fgets($stream, OperationalRecords::MAX_BYTES + 1);
            }
            $tail = stream_get_contents($stream, OperationalRecords::MAX_BYTES);
            if (false === $tail) {
                throw new OperationFailed('diagnostics.log_unavailable');
            }
            $incomplete = '' !== $tail && !str_ends_with($tail, "\n");
            if ($incomplete) {
                $last = strrpos($tail, "\n");
                $tail = false === $last ? '' : substr($tail, 0, $last + 1);
            }

            return [$tail, $offset > 0 || $incomplete];
        } finally {
            fclose($stream);
        }
    }

    /** @return array{resource,int} */
    private function openLog(#[SensitiveParameter] string $path): array
    {
        if ('' === $path || str_contains($path, '://') || str_contains($path, "\0")) {
            throw new InvalidInput('diagnostics.invalid_input');
        }
        if (!is_file($path)) {
            throw new OperationFailed('diagnostics.log_unavailable');
        }
        $stream = @fopen($path, 'rb');
        if (false === $stream) {
            throw new OperationFailed('diagnostics.log_unavailable');
        }
        $stat = fstat($stream);
        if (false === $stat || 0100000 !== ($stat['mode'] & 0170000)) {
            fclose($stream);
            throw new OperationFailed('diagnostics.log_unavailable');
        }

        return [$stream, $stat['size']];
    }

    /** @return array<string,mixed> */
    private function logs(InputInterface $input, AuthenticatedAccount $actor): array
    {
        $after = $input->getOption('after');

        return $this->diagnostics->logs(
            $actor,
            null === $after ? null : Identity::fromString($this->text($after)),
            $this->limit($input),
            $this->optional($input->getOption('action')),
            $this->optional($input->getOption('result')),
        );
    }

    private function optional(mixed $value): ?string
    {
        return null === $value ? null : $this->text($value);
    }
}

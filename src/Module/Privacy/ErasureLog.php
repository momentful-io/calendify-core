<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/** Operator-owned JSON Lines outside the restorable database. No intents or replay state. */
final readonly class ErasureLog
{
    public function __construct(private string $directory, private int $retentionDays = 30)
    {
        if ('' === $directory || !str_starts_with($directory, '/') || $retentionDays < 0 || $retentionDays > 3650) {
            throw new InvalidInput('erasure_log.invalid_configuration');
        }
    }

    /** The application calls this only after its account-erasure transaction commits. */
    public function append(Identity $account, DateTimeImmutable $at): bool
    {
        if (0 === $this->retentionDays) {
            return false;
        }
        $line = json_encode(['account' => (string) $account, 'erasedAt' => $this->utc($at)], \JSON_THROW_ON_ERROR)
            . "\n";
        $this->locked(function (string $path) use ($line): void {
            $file = $this->open($path, 'a+b');
            try {
                if (0 !== fseek($file, 0, \SEEK_END) || false === ($length = ftell($file))) {
                    throw new EnvironmentFailure('erasure_log.read_failed');
                }
                if ($length > 0 && (0 !== fseek($file, -1, \SEEK_END) || "\n" !== fgetc($file))) {
                    throw new EnvironmentFailure('erasure_log.invalid_record');
                }
                if (\strlen($line) !== fwrite($file, $line) || !fflush($file)) {
                    throw new EnvironmentFailure('erasure_log.write_failed');
                }
            } finally {
                fclose($file);
            }
        });

        return true;
    }

    private function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @template T
     * @param callable(string):T $work
     *
     * @return T
     */
    private function locked(callable $work): mixed
    {
        // The private directory is controlled by the operator, never by upload/request input.
        if (is_link($this->directory) || (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true))) {
            throw new EnvironmentFailure('erasure_log.directory_unavailable');
        }
        $lock = $this->open($this->directory . '/erasure.lock', 'c+b');
        try {
            if (!flock($lock, \LOCK_EX)) {
                throw new EnvironmentFailure('erasure_log.lock_failed');
            }

            return $work($this->directory . '/erasure.jsonl');
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    /** @return resource */
    private function open(string $path, string $mode): mixed
    {
        if (is_link($path)) {
            throw new EnvironmentFailure('erasure_log.file_unavailable');
        }
        $file = @fopen($path, $mode);
        if (false === $file) {
            throw new EnvironmentFailure('erasure_log.file_unavailable');
        }
        if (!chmod($path, 0600)) {
            fclose($file);
            throw new EnvironmentFailure('erasure_log.file_unavailable');
        }

        return $file;
    }

    /** Latest retained erasure per UUID. Inspection never changes the database or log.
     * @return array<string,string> Account UUID => UTC erasure time
     */
    public function accounts(DateTimeImmutable $now): array
    {
        return $this->locked(function (string $path) use ($now): array {
            $accounts = [];
            foreach ($this->records($path, $now) as $record) {
                $accounts[$record['account']] = max($accounts[$record['account']] ?? '', $record['erasedAt']);
            }

            return $accounts;
        });
    }

    /** @return Generator<int,array{account:string,erasedAt:string}> */
    private function records(string $path, DateTimeImmutable $now): Generator
    {
        if (!is_file($path)) {
            return;
        }
        $file = $this->open($path, 'rb');
        $cutoff = $this->utc($now->modify('-' . $this->retentionDays . ' days'));
        try {
            while (false !== ($line = fgets($file, 256))) {
                $record = $this->record($line);
                if ($record['erasedAt'] > $cutoff && 0 !== $this->retentionDays) {
                    yield $record;
                }
            }
            if (!feof($file)) {
                throw new EnvironmentFailure('erasure_log.read_failed');
            }
        } finally {
            fclose($file);
        }
    }

    /** Validate the two-field external record without exposing malformed input.
     * @return array{account:string,erasedAt:string}
     */
    private function record(string $line): array
    {
        try {
            $record = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if (!\is_array($record) || array_keys($record) !== ['account', 'erasedAt']
                || !\is_string($record['account'])
                || !\is_string($record['erasedAt'])
                || !preg_match(
                    '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D',
                    $record['erasedAt'],
                )) {
                throw new UnexpectedValueException();
            }
            Identity::fromString($record['account']);
        } catch (JsonException|InvalidArgumentException|UnexpectedValueException) {
            throw new EnvironmentFailure('erasure_log.invalid_record');
        }

        return $record;
    }

    /** Explicit scheduled/CLI maintenance; ordinary requests never prune. */
    public function prune(DateTimeImmutable $now): int
    {
        return $this->locked(function (string $path) use ($now): int {
            if (!is_file($path)) {
                return 0;
            }
            $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
            $file = $this->open($temporary, 'xb');
            $kept = 0;
            try {
                foreach ($this->records($path, $now) as $record) {
                    $line = json_encode($record, \JSON_THROW_ON_ERROR) . "\n";
                    if (\strlen($line) !== fwrite($file, $line)) {
                        throw new EnvironmentFailure('erasure_log.write_failed');
                    }
                    ++$kept;
                }
                if (!fflush($file) || !rename($temporary, $path)) {
                    throw new EnvironmentFailure('erasure_log.write_failed');
                }

                return $kept;
            } finally {
                fclose($file);
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        });
    }
}

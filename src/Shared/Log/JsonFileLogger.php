<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Log;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use LogicException;
use Psr\Log\AbstractLogger;
use Stringable;

/** Ordinary redacted security/activity files, rotated daily; retention is explicit CLI work. */
final class JsonFileLogger extends AbstractLogger
{
    public function __construct(private readonly string $directory, private readonly int $retentionDays = 30)
    {
        if ('' === $directory || !str_starts_with($directory, '/') || $retentionDays < 0 || $retentionDays > 3650) {
            throw new InvalidInput('log.invalid_directory');
        }
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (0 === $this->retentionDays) {
            return;
        }
        $fields = $this->fields($level, $message, $context);
        $fields['occurredAt'] ??= gmdate('Y-m-d\TH:i:s.000000\Z');
        $channel = preg_match(
            '/\A(?:authentication\.|authorization\.|account\.(?:reset|password|email|confirmation))/',
            $message,
        ) ? 'security' : 'activity';
        $this->directory();
        $path = $this->directory . '/' . $channel . '-' . substr($fields['occurredAt'], 0, 10) . '.jsonl';
        $this->append($path, json_encode($fields, \JSON_THROW_ON_ERROR) . "\n");
    }

    /** @phpstan-assert string $message
     * @param array<string,mixed> $context
     *
     * @return array<string,string>
     */
    private function fields(mixed $level, string|Stringable $message, array $context): array
    {
        if (!\is_string($message) || !preg_match('/\A[a-z][a-z0-9_.]{0,95}\z/D', $message)
            || !\in_array(
                $level,
                ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
                true,
            )) {
            throw new InvalidInput('log.invalid_event');
        }

        return ['event' => $message, 'level' => $level] + $this->safeFields($context, $message);
    }

    /** Keep the common event-field allowlist in one place.
     * @param array<string,mixed> $context
     *
     * @return array<string,string>
     */
    private function safeFields(array $context, string $event): array
    {
        $fields = [];
        foreach ($context as $key => $value) {
            if ($this->safe($key, $value, $event)) {
                $fields[$key] = $value;
            }
        }

        return $fields;
    }

    /** @phpstan-assert-if-true =string $value */
    private function safe(string $key, mixed $value, string $event): bool
    {
        if (!\is_string($value)) {
            return false;
        }

        return match ($key) {
            'id', 'actor', 'resource', 'credential' => 1 === preg_match(
                '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D',
                $value,
            ),
            'action', 'result', 'reasonCode' => 1 === preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/D', $value),
            'resourceVersion', 'accessVersion' => 1 === preg_match('/\A[0-9]{1,20}\z/D', $value),
            'correlation' => 1 === preg_match('/\A[0-9a-f]{32}\z/D', $value),
            'occurredAt' => 1 === preg_match(
                '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D',
                $value,
            ),
            'moderationReason' => \in_array(
                $event,
                [
                    'moderation.hold',
                    'moderation.release',
                    'moderation.inspect',
                    'discovery.enable',
                    'discovery.disable',
                    'account.status',
                ],
                true,
            )
                && mb_check_encoding($value, 'UTF-8')
                && '' !== trim($value)
                && mb_strlen($value, 'UTF-8') <= 2000
                && !str_contains($value, "\0"),
            default => false,
        };
    }

    private function directory(): void
    {
        if (is_link($this->directory) || (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true))) {
            throw new EnvironmentFailure('log.directory_unavailable');
        }
    }

    /** Append one complete record under the file lock; an incomplete tail is an error. */
    private function append(string $path, string $line): void
    {
        if (is_link($path)) {
            throw new EnvironmentFailure('log.file_unavailable');
        }
        $file = @fopen($path, 'a+b');
        if (false === $file) {
            throw new EnvironmentFailure('log.file_unavailable');
        }
        try {
            if (!chmod($path, 0600) || !flock($file, \LOCK_EX)) {
                throw new EnvironmentFailure('log.write_failed');
            }
            $this->completeTail($file);
            if (\strlen($line) !== @fwrite($file, $line) || !fflush($file)) {
                throw new EnvironmentFailure('log.write_failed');
            }
        } finally {
            flock($file, \LOCK_UN);
            fclose($file);
        }
    }

    /** @param resource $file */
    private function completeTail(mixed $file): void
    {
        if (0 !== fseek($file, 0, \SEEK_END) || false === ($length = ftell($file))) {
            throw new EnvironmentFailure('log.read_failed');
        }
        if ($length > 0 && (0 !== fseek($file, -1, \SEEK_END) || "\n" !== fgetc($file))) {
            throw new EnvironmentFailure('log.invalid_record');
        }
    }

    /** Explicit operator inspection. Unknown/private fields are never returned.
     * @return array{items:list<array<string,string>>,more:bool,ignoredLines:int}
     */
    public function read(
        DateTimeImmutable $now,
        int $limit = 100,
        ?string $before = null,
        ?string $action = null,
        ?string $result = null,
        ?string $channel = null,
    ): array {
        if ($limit < 1 || $limit > 1000 || !\in_array($channel, [null, 'security', 'activity'], true)) {
            throw new InvalidInput('log.invalid_input');
        }
        $items = [];
        $ignored = 0;
        $matches = 0;
        $cutoff = $now
            ->setTimezone(new DateTimeZone('UTC'))->modify('-' . $this->retentionDays . ' days')->format(
                'Y-m-d\TH:i:s.u\Z',
            );
        foreach ($this->files($channel) as $path) {
            foreach ($this->lines($path) as $line) {
                $safe = $this->record($line);
                if (null === $safe) {
                    ++$ignored;
                    continue;
                }
                if (!$this->matches($safe, $cutoff, $before, $action, $result)) {
                    continue;
                }
                ++$matches;
                $items[] = $safe;
                usort($items, static fn(array $left, array $right): int => strcmp($right['id'], $left['id']));
                if (\count($items) > $limit) {
                    array_pop($items);
                }
            }
        }

        return ['items' => $items, 'more' => $matches > $limit, 'ignoredLines' => $ignored];
    }

    /** @return list<string> */
    private function files(?string $channel = null): array
    {
        if (is_link($this->directory)) {
            throw new EnvironmentFailure('log.directory_unavailable');
        }
        $paths = [];
        foreach (null === $channel ? ['security', 'activity'] : [$channel] as $name) {
            foreach (glob($this->directory . '/' . $name . '-????-??-??.jsonl') ?: [] as $path) {
                if (preg_match('/\A(?:security|activity)-\d{4}-\d{2}-\d{2}\.jsonl\z/D', basename($path))) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /** Read one ordinary file with deterministic closure and I/O failure reporting.
     * @return Generator<int,string>
     */
    private function lines(string $path): Generator
    {
        if (is_link($path) || false === ($file = @fopen($path, 'rb'))) {
            throw new EnvironmentFailure('log.file_unavailable');
        }
        try {
            while (false !== ($line = fgets($file, 32768))) {
                yield $line;
            }
            if (!feof($file)) {
                throw new EnvironmentFailure('log.read_failed');
            }
        } finally {
            fclose($file);
        }
    }

    /** Return only recognized safe fields, or reject a malformed record.
     * @return array<string,string>|null
     */
    private function record(string $line): ?array
    {
        $row = json_decode($line, true);
        if (!\is_array($row) || !isset($row['id'], $row['occurredAt'], $row['event']) || !\is_string($row['event'])
            || !preg_match('/\A[a-z][a-z0-9_.]{0,95}\z/D', $row['event'])) {
            return null;
        }
        $safe = ['event' => $row['event']] + $this->safeFields($row, $row['event']);

        return isset($safe['id'], $safe['occurredAt']) ? $safe : null;
    }

    /** @param array<string,string> $safe */
    private function matches(array $safe, string $cutoff, ?string $before, ?string $action, ?string $result): bool
    {
        if (0 === $this->retentionDays || $safe['occurredAt'] <= $cutoff || (null !== $before && $safe['id'] >= $before)
            || (null !== $action && $safe['event'] !== $action)
            || (null !== $result && ($safe['result'] ?? null) !== $result)) {
            return false;
        }

        return true;
    }

    /** Daily rotation retention: expire old day files, never prune during a request. */
    public function prune(DateTimeImmutable $now): int
    {
        $cutoff = $now
            ->setTimezone(new DateTimeZone('UTC'))->modify('-' . $this->retentionDays . ' days')->format('Y-m-d');
        $deleted = 0;
        foreach ($this->files() as $path) {
            if (1 !== preg_match('/-(\d{4}-\d{2}-\d{2})\.jsonl\z/D', $path, $date)) {
                throw new LogicException('log.invalid_day_file');
            }
            if (0 !== $this->retentionDays && $date[1] >= $cutoff) {
                continue;
            }
            if (is_link($path) || !@unlink($path)) {
                throw new EnvironmentFailure('log.prune_failed');
            }
            ++$deleted;
        }

        return $deleted;
    }
}

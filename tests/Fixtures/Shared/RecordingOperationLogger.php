<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Psr\Log\AbstractLogger;
use Stringable;

/** Captures redacted synthetic operation metadata at the actual PSR logging boundary. */
final class RecordingOperationLogger extends AbstractLogger
{
    /** @var list<array<string,mixed>> */
    private array $events = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->events[] = ['event' => (string) $message, 'level' => $level] + $context;
    }

    /** Returns the events emitted by operations through the shared logging port.
     * @return list<array<string,mixed>>
     */
    public function events(): array
    {
        return $this->events;
    }

    /** Selects captured events by their actual Core machine code and optional result.
     * @return list<array<string,mixed>>
     */
    public function matching(string $event, ?string $result = null): array
    {
        return array_values(
            array_filter(
                $this->events,
                static fn(array $row): bool => $row['event'] === $event
                    && (null === $result
                        || $row['result'] === $result),
            ),
        );
    }
}

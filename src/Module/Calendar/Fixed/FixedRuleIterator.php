<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedRuleQuery;
use Doctrine\DBAL\Connection;
use Generator;

/**
 * @internal Authoritative originals from one classified, currently authorized scope, in native DATE or UTC order.
 * The iterator composes typed slots, fixed SQL and the existing current-authorization scope.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class FixedRuleIterator
{
    public function __construct(
        private Connection $connection,
        private PreparedFixedScope $prepared,
        private FixedReadQueries $fixedReadQueries,
        private bool $bulk = false,
        private bool $descending = false,
        private int $pageSize = 32,
    ) {}

    /**
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     *
     * @return list<Generator<int,array{string,string,OccurrenceSlot}>>
     */
    public function streams(ReadWindow $window, ?array $resume): array
    {
        $this->prepared->requireConnection($this->connection);
        if ($this->bulk || $this->descending) {
            return [
                $this->iterate($window, false, null, null),
                $this->iterate($window, true, null, null),
            ];
        }
        $query = (new FixedRuleQuery($this->prepared->query(), $this->batchSize()))->first($window, $resume);
        $first = [null, null];
        if (null !== $query) {
            [$sql, $parameters, $types] = $query;
            $first = [[], []];
            foreach (($this->fixedReadQueries)->firstRows($sql, $parameters, $types) as $row) {
                $first['zoned' === $row['shape'] ? 1 : 0][] = $row;
            }
        }

        return [
            $this->iterate($window, false, $resume, $first[0]),
            $this->iterate($window, true, $resume, $first[1]),
        ];
    }

    /**
     * @param array{date:string,utc:string,date_key?:string,utc_key?:string}|null $resume
     * @param list<array<string,mixed>>|null $first Already selected bounded frontier; null uses the same source query
     *
     * @return Generator<int,array{string,string,OccurrenceSlot}>
     */
    private function iterate(ReadWindow $window, bool $zoned, ?array $resume, ?array $first): Generator
    {
        $this->prepared->requireConnection($this->connection);
        $query = new FixedRuleQuery($this->prepared->query(), $this->batchSize(), $this->descending);
        $after = null;
        do {
            if (null !== $first) {
                $rows = $first;
                $first = null;
            } else {
                $this->prepared->requireConnection($this->connection);
                [$sql, $parameters, $types] = $query->batch($window, $zoned, $resume, $after);
                $rows = $this->fixedReadQueries->nextRows($sql, $parameters, $types);
            }
            yield from $this->slots($rows);
            $after = $this->last(
                end($rows),
                $query->sourceOrdered() ? 'content_id' : ($zoned ? 'start_utc' : 'start_date'),
            );
        } while ($query->batchSize === \count($rows));
    }

    /** Large pages refill once per bounded native domain rather than rescanning the same source four times. */
    private function batchSize(): int
    {
        return $this->bulk ? 500 : ($this->pageSize > 32 ? 128 : 32);
    }

    /**
     * Apply current authority to every fetched candidate before yielding an ordered slot.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return Generator<int, array{string, string, OccurrenceSlot}>
     */
    private function slots(array $rows): Generator
    {
        $readable = $this->prepared->readable($rows);
        foreach ($readable as $row) {
            $time = OccurrenceTime::fromColumns(
                array_map(static fn(mixed $value): ?string => null === $value ? null : (string) $value, $row),
            );
            $slot = new OccurrenceSlot('unit', $time);
            yield [(string) $row['content_uuid'], (string) $row['series_uuid'], $slot];
        }
    }

    /** @param array<string,mixed>|false $row
     * @return array{string,string,string}|null
     */
    private function last(array|false $row, string $field): ?array
    {
        if (false === $row) {
            return null;
        }

        return [(string) $row[$field], (string) $row['id'], bin2hex((string) $row['identity_digest'])];
    }

    /**
     * @param array{date:string,utc:string}|null $resume
     *
     * @return Generator<int,array{string,string,OccurrenceSlot}>
     */
    public function history(bool $zoned, string $until, bool $ascending, ?array $resume): Generator
    {
        $query = new FixedRuleQuery($this->prepared->query());
        $after = null;
        do {
            $this->prepared->requireConnection($this->connection);
            [$sql, $parameters, $types] = $query->history($zoned, $until, $ascending, $resume, $after);
            $rows = $this->fixedReadQueries->nextRows($sql, $parameters, $types);
            yield from $this->slots($rows);
            $after = $this->last(end($rows), $zoned ? 'start_utc' : 'start_date');
        } while (32 === \count($rows));
    }
}

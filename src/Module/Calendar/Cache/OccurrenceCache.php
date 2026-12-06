<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Cache;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Module\Calendar\Persistence\CacheQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceRows;
use Calendify\Core\Module\Calendar\Preparation\CandidateChangeCapture;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** The owner publication lock serializes all legitimate cache and authoring writers.
 * @internal
 */
final readonly class OccurrenceCache
{
    private OccurrenceRows $rows;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private CacheQueries $cacheQueries,
        private CandidateChangeCapture $candidateChangeCapture,
    ) {
        $this->rows = new OccurrenceRows();
    }

    /** @return list<OccurrenceSlot>|null Null is a cache miss, distinct from complete empty. */
    public function load(SeriesSnapshot $snapshot): ?array
    {
        return $this->loadBatch([$snapshot])['r' . $snapshot->seriesKey];
    }

    /**
     * @param list<SeriesSnapshot> $snapshots
     *
     * @return array<string, list<OccurrenceSlot>|null>
     */
    public function loadBatch(array $snapshots): array
    {
        $this->batchSize($snapshots);
        $units = [];
        $slots = [];
        foreach ($snapshots as $snapshot) {
            $units['r' . $snapshot->seriesKey] = $snapshot;
            $slots['r' . $snapshot->seriesKey] = null;
        }
        $coverage = $this->cacheQueries->coverage($snapshots);
        $valid = [];
        foreach ($coverage as $row) {
            $key = 'r' . $row['unit_id'];
            $snapshot = $units[$key];
            if ($row['fingerprint'] === $snapshot->fingerprint && null !== $snapshot->preparationIdentity
                && ($row['preparation_identity'] ?? null) === $snapshot->preparationIdentity
                && $this->contains($row, $snapshot)) {
                $valid[$key] = $row;
                $slots[$key] = [];
            }
        }
        if ([] !== $valid) {
            $slots = $this->loadRows($units, $valid, $slots);
        }

        return $slots;
    }

    /** @param list<mixed> $rows */
    private function batchSize(array $rows): void
    {
        if ([] === $rows || \count($rows) > 500) {
            throw new LogicException('evaluation.invalid_unit_batch');
        }
    }

    /** @param array<string, mixed> $coverage */
    private function contains(array $coverage, SeriesSnapshot $snapshot): bool
    {
        return (string) $coverage['date_from'] <= (string) $snapshot->window->dateFrom
            && (string) $coverage['date_until'] >= (string) $snapshot->window->dateUntil
            && (string) $coverage['utc_from'] <= $snapshot->window->utcFrom->format('Y-m-d H:i:s.u')
            && (string) $coverage['utc_until'] >= $snapshot->window->utcUntil->format('Y-m-d H:i:s.u');
    }

    /**
     * @param array<string, SeriesSnapshot> $units
     * @param array<string, array<string, mixed>> $coverage
     * @param array<string, list<OccurrenceSlot>|null> $slots
     *
     * @return array<string, list<OccurrenceSlot>|null>
     */
    private function loadRows(array $units, array $coverage, array $slots): array
    {
        $ids = array_map(static fn(array $row): string => (string) $row['unit_id'], array_values($coverage));
        $result = $this->cacheQueries->occurrenceRows($ids);
        $seen = [];
        $bad = [];
        while (false !== ($row = $result->fetchAssociative())) {
            $key = 'r' . $row['unit_id'];
            $snapshot = $units[$key];
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $slot = $this->rows->decode($row, $snapshot);
            if (null === $slot) {
                $bad[$key] = true;
            } elseif ($slot->time->overlaps($snapshot->window)) {
                $slots[$key][] = $slot;
            }
        }
        $result->free();
        foreach ($coverage as $key => $row) {
            if (isset($bad[$key]) || (string) ($seen[$key] ?? 0) !== (string) $row['expected_row_count']) {
                $slots[$key] = null;
            }
        }

        return $slots;
    }

    /** Optional derived assurance uses the same canonical provider/exception evaluation.
     * Valid-looking time changes, equal-count substitution and replay must not pass as a clean hit.
     *
     * @param list<SeriesSnapshot> $snapshots
     * @param array<string,list<OccurrenceSlot>|null> $loaded
     *
     * @return array<string,list<OccurrenceSlot>|null>
     */
    public function verifyBatch(array $snapshots, array $loaded, SeriesEvaluator $evaluator): array
    {
        foreach ($snapshots as $snapshot) {
            $key = 'r' . $snapshot->seriesKey;
            if (null === $loaded[$key]) {
                continue;
            }
            $expected = $evaluator->evaluate($snapshot->rule, $snapshot->exceptions, $snapshot->window);
            if ($this->slotValues($expected) !== $this->slotValues($loaded[$key])) {
                $loaded[$key] = null;
            }
        }

        return $loaded;
    }

    /** @param list<OccurrenceSlot> $slots
     * @return array<string,array<string,mixed>>
     */
    public function slotValues(array $slots): array
    {
        $result = [];
        foreach ($slots as $slot) {
            $columns = $slot->time->columns();
            $result[$slot->originalKey] = $columns;
        }
        ksort($result, \SORT_STRING);

        return $result;
    }

    /** @param list<OccurrenceSlot> $slots */
    public function replace(SeriesSnapshot $captured, SeriesSnapshot $current, array $slots): void
    {
        $this->replaceBatch([[$captured, $current, $slots]]);
    }

    /**
     * @param list<array{SeriesSnapshot, SeriesSnapshot, list<OccurrenceSlot>}> $units
     */
    public function replaceBatch(array $units): void
    {
        $this->requireTransaction();
        $this->batchSize($units);
        $ids = [];
        $rows = [];
        $coverage = [];
        foreach ($units as [$captured, $current, $slots]) {
            if (isset($ids['r' . $current->seriesKey])) {
                throw new LogicException('evaluation.duplicate_unit_batch');
            }
            $ids['r' . $current->seriesKey] = $current->seriesKey;
            [$output, $complete] = $this->replacement($captured, $current, $slots);
            array_push($rows, ...$output);
            $coverage[] = $complete;
        }
        // Replacing a shared unit cascades its ordering references in every root, not just
        // the root that requested maintenance. Reattach or invalidate those roots atomically.
        $this->candidateChangeCapture->changed(
            array_values(array_unique(array_map(static fn(array $unit): string => $unit[1]->contentKey, $units))),
            cacheOnly: true,
        );
        $this->cacheQueries->removeCoverage($ids);
        $this->cacheQueries->removeOccurrences($ids);
        $this->insertRows('cache_occurrence', $rows, ['occurrence_key', 'generation_token', 'fingerprint']);
        $this->insertRows(
            'cache_evaluation_coverage',
            $coverage,
            ['generation_token', 'fingerprint', 'preparation_identity'],
        );
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('evaluation.cache_requires_transaction');
        }
    }

    /**
     * @param list<OccurrenceSlot> $slots
     *
     * @return array{list<array<string, mixed>>, array<string, mixed>}
     */
    private function replacement(SeriesSnapshot $captured, SeriesSnapshot $current, array $slots): array
    {
        if (!$current->writeLocked || !$captured->sameInputs($current)) {
            throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
        }
        if ($captured->previousGeneration !== $current->previousGeneration) {
            throw new OperationFailed('evaluation.generation_changed');
        }

        return $this->rows->encode($current, $slots, $this->clock->now());
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $binary Internal fixed column names
     */
    private function insertRows(string $table, array $rows, array $binary): void
    {
        $this->cacheQueries->insertRows($table, $rows, $binary);
    }
}

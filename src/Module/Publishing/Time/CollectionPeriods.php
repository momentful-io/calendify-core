<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Publishing\Persistence\CollectionTimeQueries;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use LogicException;

/**
 * Maintained collection metadata, never a rule that moves or grants access to children.
 * Supported writes refresh current bounds inside their existing transaction. Unknown or
 * unanchored members make the whole envelope unavailable, rather than publishing partial bounds.
 *
 * Collaborators are the shared rule evaluator, scalar persistence and temporal values;
 * keeping them here avoids an independent evaluator or per-type aggregation handlers.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @phpstan-type Period array{complete:bool,dateFrom:?string,dateUntil:?string,startUtc:?string,endUtc:?string}
 *
 * @internal
 */
final readonly class CollectionPeriods
{
    /** Maintenance composition is privileged local assurance, never ordinary read authority. */
    public function __construct(
        private SeriesDefinitions $seriesDefinitions,
        private readonly Connection $connection,
        private readonly PeriodBatch $periodBatch,
        private readonly CollectionTimeQueries $collectionTimeQueries,
        private readonly PeriodReadAdmission $admission,
        private readonly RuleQueries $ruleQueries,
        private readonly bool $maintenance = false,
    ) {}

    /** Deduplicate affected roots within an atomic write; refresh all before its commit.
     * @template T
     *
     * @param callable():T $write
     *
     * @return T
     */
    public function batch(callable $write): mixed
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        if (null !== $this->periodBatch->pending) {
            return $write();
        }
        $this->periodBatch->pending = [];
        try {
            $result = $write();
            $changed = array_keys($this->periodBatch->pending);
        } finally {
            $this->periodBatch->pending = null;
        }
        $this->changed(array_map(strval(...), $changed));

        return $result;
    }

    /** @param list<string> $changed Changed contents/collections or surviving deletion parents. */
    public function changed(array $changed): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        if (null !== $this->periodBatch->pending) {
            $pending = $this->periodBatch->pending;
            foreach ($changed as $id) {
                $pending[$id] = true;
            }
            $this->periodBatch->pending = $pending;

            return;
        }
        $queries = $this->collectionTimeQueries;
        $pending = $this->affected($queries, $changed, true);
        if ([] === $pending) {
            return;
        }
        $version = (new TimeDataVersion())->current();
        $ready = $queries->timeVersionReady($version);
        for ($depth = 0; [] !== $pending; ++$depth) {
            if ($depth > 8) {
                throw new OperationFailed('composition.depth_exceeded');
            }
            foreach ($pending as $collection) {
                $this->refresh($queries, $collection, $version, $ready);
            }
            $pending = $this->affected($queries, $pending, false);
        }
        if ($version !== (new TimeDataVersion())->current()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }
    }

    /** @param list<string> $ids
     * @return list<string>
     */
    private function affected(CollectionTimeQueries $queries, array $ids, bool $includeSelf): array
    {
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($queries->affected($chunk, $includeSelf) as $id) {
                $found[$id] = true;
            }
        }
        $result = array_map(strval(...), array_keys($found));
        sort($result, \SORT_STRING);

        return $result;
    }

    /** Explicit source-check policy: recapture current bounds without publishing a read-time edit.
     * @return Period
     */
    public function current(string $collection): array
    {
        $queries = $this->collectionTimeQueries;
        $version = (new TimeDataVersion())->current();
        if (!$queries->timeVersionReady($version)) {
            return $this->empty(false);
        }
        $period = $this->collect($queries, $collection, $version, []);
        if ($version !== (new TimeDataVersion())->current()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }

        return $period;
    }

    /** @return Period */
    private function empty(bool $complete = true): array
    {
        return ['complete' => $complete, 'dateFrom' => null, 'dateUntil' => null, 'startUtc' => null, 'endUtc' => null];
    }

    /** @param list<string>|null $verificationPath null uses maintained children; a source check recaptures them
     * @return Period
     */
    private function collect(
        CollectionTimeQueries $queries,
        string $collection,
        string $version,
        ?array $verificationPath = null,
    ): array {
        $verificationPath = $this->verificationPath($collection, $verificationPath);
        $period = $this->empty();
        $after = '0';
        do {
            $members = $queries->periodMembers($collection, $after);
            foreach ($members as $member) {
                if (0 !== (int) $member['offset_days'] || 0 !== (int) $member['offset_seconds']) {
                    return $this->empty(false);
                }
            }
            $contents = array_values(array_filter($members, static fn(array $row): bool => 'content' === $row['kind']));
            $definitions = $this->definitions($contents, $version);
            if (null === $definitions) {
                return $this->empty(false);
            }
            foreach ($members as $member) {
                $part = 'collection' === $member['kind'] ? $this->nested(
                    $queries,
                    $queries->period((string) $member['id']),
                    $version,
                    $verificationPath,
                ) : $this->content($definitions['p' . $member['id']] ?? []);
                if (!$part['complete']) {
                    return $this->empty(false);
                }
                $period = $this->merge($period, $part);
                $after = (string) $member['placement_id'];
            }
        } while (500 === \count($members));

        return $period;
    }

    /** @param list<string>|null $path
     * @return list<string>|null
     */
    private function verificationPath(string $collection, ?array $path): ?array
    {
        if (null === $path) {
            return null;
        }
        if (\in_array($collection, $path, true) || \count($path) > 8) {
            throw new OperationFailed('composition.invalid_graph');
        }
        if (!$this->maintenance) {
            $this->admission->assertAvailable($collection);
        }
        $path[] = $collection;

        return $path;
    }

    /** @param list<array<string,mixed>> $contents
     * @return array<string,list<PreparedRuleDefinition>>|null
     */
    private function definitions(array $contents, string $version): ?array
    {
        // Current fixed/relative normalization is shared with ordinary evaluation. This
        // metadata has no anchor for personal/relative or unsupported future formats.
        try {
            return (new AuthoredRuleDefinitions(
                seriesDefinitions: $this->seriesDefinitions,
                evaluator: new SeriesEvaluator(RuleRegistry::builtins()),
                ruleQueries: $this->ruleQueries,
            ))->capture($contents, $version, semanticContext: false);
        } catch (InvalidArgumentException|DomainException) {
            return null;
        }
    }

    /** @param array<string,mixed>|false $member
     * @param list<string>|null $verificationPath
     *
     * @return Period
     */
    private function nested(
        CollectionTimeQueries $queries,
        array|false $member,
        string $version,
        ?array $verificationPath,
    ): array {
        if (false === $member || !(bool) $member['derive_period_from_members']) {
            return $this->empty(false);
        }
        if (null !== $verificationPath) {
            return $this->collect($queries, (string) $member['id'], $version, $verificationPath);
        }
        if (!(bool) $member['derived_period_complete'] || $version !== $member['derived_time_version']) {
            return $this->empty(false);
        }

        return [
            'complete' => true,
            'dateFrom' => $member['derived_date_from'],
            'dateUntil' => $member['derived_date_until'],
            'startUtc' => $member['derived_start_utc'],
            'endUtc' => $member['derived_end_utc'],
        ];
    }

    /** @param list<PreparedRuleDefinition> $definitions
     * @return Period
     */
    private function content(array $definitions): array
    {
        if ([] === $definitions) {
            return $this->empty(false);
        }
        $period = $this->empty();
        foreach ($definitions as $definition) {
            if (FixedRuleProvider::KEY !== $definition->rule->provider || [] !== $definition->exceptions) {
                return $this->empty(false);
            }
            $time = $definition->prepared->original(null, 'unit');
            if (null === $time || null === ($time->endUtc ?? $time->endDate)) {
                return $this->empty(false);
            }
            $period = $this->merge($period, $this->bounds($time));
        }

        return $period;
    }

    /** @param Period $left
     * @param Period $right
     *
     * @return Period
     */
    private function merge(array $left, array $right): array
    {
        foreach (['dateFrom', 'dateUntil', 'startUtc', 'endUtc'] as $field) {
            if (null !== $right[$field]) {
                $left[$field] = null === $left[$field]
                    ? $right[$field]
                    : (\in_array(
                        $field,
                        ['dateFrom', 'startUtc'],
                        true,
                    ) ? min($left[$field], $right[$field]) : max($left[$field], $right[$field]));
            }
        }

        return $left;
    }

    /** @return Period */
    private function bounds(OccurrenceTime $time): array
    {
        return [
            'complete' => true,
            'dateFrom' => $time->startDate,
            'dateUntil' => $time->endDate,
            'startUtc' => $time->startUtc,
            'endUtc' => $time->endUtc,
        ];
    }

    private function refresh(CollectionTimeQueries $queries, string $collection, string $version, bool $ready): void
    {
        $policy = $queries->lockPeriod($collection);
        if (false === $policy || !(bool) $policy['derive_period_from_members']) {
            return;
        }
        $queries->storePeriod(
            $collection,
            $ready ? $this->collect($queries, $collection, $version) : $this->empty(false),
            $version,
        );
    }

    /** Current period fields on the admitted parent's access revision. */
    public function view(string $collection, string $accessVersion, ?ReadPolicy $policies = null): ?CollectionPeriod
    {
        $row = $this->collectionTimeQueries->period($collection, $accessVersion);
        if (false === $row || !(bool) $row['derive_period_from_members']) {
            return null;
        }
        if ($this->admission->sourceChecksRequired($collection, $policies)) {
            $current = $this->current($collection);

            return new CollectionPeriod(
                $current['complete'],
                $current['dateFrom'],
                $current['dateUntil'],
                $current['startUtc'],
                $current['endUtc'],
            );
        }

        return $this->storedView($row);
    }

    /** @param array<string,mixed> $row */
    private function storedView(array $row): CollectionPeriod
    {
        $complete = (bool) $row['derived_period_complete']
            && $row['derived_time_version'] === (new TimeDataVersion())->current();

        return new CollectionPeriod(
            $complete, $complete ? $row['derived_date_from'] : null, $complete ? $row['derived_date_until'] : null,
            $complete ? $row['derived_start_utc'] : null, $complete ? $row['derived_end_utc'] : null,
        );
    }

    /** Existing privileged check/repair/rebuild: only periods in the captured scope are covered.
     * @param list<string> $collections
     *
     * @return array{int,int} Discrepancies, derived units written
     */
    public function reconcile(array $collections, MaintenanceAction $action): array
    {
        if (!$this->maintenance || !$this->connection->isTransactionActive()) {
            throw new LogicException('freshness.maintenance_scope_required');
        }
        $queries = $this->collectionTimeQueries;
        $version = (new TimeDataVersion())->current();
        $discrepancies = $written = 0;
        foreach ($collections as $collection) {
            $stored = $queries->period($collection);
            if (false === $stored || !(bool) $stored['derive_period_from_members']) {
                continue;
            }
            $current = $this->current($collection);
            $different = $stored['derived_time_version'] !== $version || $current !== $this->stored($stored);
            $discrepancies += (int) $different;
            if ($action->shouldWrite($different)) {
                $queries->storePeriod($collection, $current, $version);
                ++$written;
            }
        }

        return [$discrepancies, $written];
    }

    /** @param array<string,mixed> $row
     * @return Period
     */
    private function stored(array $row): array
    {
        return [
            'complete' => (bool) $row['derived_period_complete'],
            'dateFrom' => $row['derived_date_from'],
            'dateUntil' => $row['derived_date_until'],
            'startUtc' => $row['derived_start_utc'],
            'endUtc' => $row['derived_end_utc'],
        ];
    }
}

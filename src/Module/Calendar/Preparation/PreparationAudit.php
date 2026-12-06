<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\MaintenanceQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Operation\OperationScope;
use Doctrine\DBAL\Connection;

/** Privileged local source/derived audit. Results contain coverage/codes, never authored payloads.
 * Reuses the ordinary definition/evaluator/cache protocol; execution/scheduling is separate.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PreparationAudit
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private OperationScope $operationScope,
        private OccurrenceCache $occurrenceCache,
        private MaintenanceQueries $maintenanceQueries,
        private CandidateOrderPreparation $candidateOrderPreparation,
        private CandidateCoverage $candidateCoverage,
        private CollectionReadMetadata $collectionReadMetadata,
        private CollectionClassification $collectionClassification,
        private CalendarMemberships $calendarMembershipsForCompact,
        private RuleQueries $ruleQueries,
        private InstallationGuard $installationGuard,
        private PublicationAccess $publicationAccess,
        private CollectionPeriods $maintenanceCollectionPeriods,
    ) {}

    /** @return array<string,mixed> */
    public function run(
        string $root,
        ReadWindow $window,
        MaintenanceAction $action,
        ReadFreshnessState $state,
        string $timeVersion,
    ): array {
        [$roots, $owners] = $this->scope($root);
        $operation = $this->operationScope->current();
        $prior = null === $operation ? [] : $operation->candidateProducing;
        if (null !== $operation) {
            foreach (array_keys($roots) as $key) {
                $operation->candidateProducing[substr($key, 1)] = true;
            }
        }
        try {
            return $this->audit($root, $roots, $owners, $window, $action, $state, $timeVersion);
        } finally {
            if (null !== $operation) {
                $operation->candidateProducing = $prior;
            }
        }
    }

    /** @return array{array<string,string>,array<string,array<string,mixed>>} */
    private function scope(string $root): array
    {
        $roots = $owners = $edges = [];
        $this->walk($root, [], $roots, $owners, $edges);

        return [$roots, $owners];
    }

    /** @param list<string> $ancestors
     * @param array<string,string> $roots
     * @param array<string,array<string,mixed>> $owners
     * @param array<string,list<array<string,mixed>>> $edges
     */
    private function walk(string $root, array $ancestors, array &$roots, array &$owners, array &$edges): void
    {
        if (\in_array($root, $ancestors, true)) {
            throw new OperationFailed('reader.collection_cycle');
        }
        $ancestors[] = $root;
        $key = 'c' . $root;
        if (!isset($roots[$key])) {
            $revision = $this->maintenanceQueries->auditRevision($root);
            if (false === $revision) {
                throw new OperationFailed('freshness.source_changed');
            }
            $roots[$key] = (string) $revision;
            $edges[$key] = [];
            $after = null;
            do {
                $rows = $this->calendarMembershipsForCompact->batch($root, $after, snapshot: true);
                array_push($edges[$key], ...$rows);
                $last = end($rows);
                $after = false === $last ? null : [(int) $last['membership_position'], (string) $last['membership_id']];
            } while (500 === \count($rows));
        }
        foreach ($edges[$key] as $row) {
            if ('collection' === $row['kind']) {
                $this->walk((string) $row['id'], $ancestors, $roots, $owners, $edges);
            } else {
                $owners['p' . $row['id']] = $row;
            }
        }
    }

    /** @param array<string,string> $roots
     * @param array<string,array<string,mixed>> $owners
     *
     * @return array<string,mixed>
     */
    private function audit(
        string $root,
        array $roots,
        array $owners,
        ReadWindow $window,
        MaintenanceAction $action,
        ReadFreshnessState $state,
        string $timeVersion,
    ): array {
        $units = 0;
        [$discrepancies, $written] = $this->classifications($roots, $action, $state);
        $evaluator = $this->seriesEvaluator;
        $definitions = new BulkSeriesDefinitions(
            connection: $this->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
        );
        $cache = $this->occurrenceCache;
        foreach (array_chunk(array_values($owners), 500) as $batch) {
            foreach ($definitions->batches($batch, $timeVersion, $window) as $snapshots) {
                $units += \count($snapshots);
                [$different, $replaced] = $this->units($snapshots, $action, $definitions, $evaluator, $cache, $window);
                $discrepancies += $different;
                $written += $replaced;
            }
        }
        [$different, $replaced] = $this->maintenanceCollectionPeriods->reconcile(
            array_map(static fn(string $key): string => substr($key, 1), array_keys($roots)),
            $action,
        );
        $discrepancies += $different;
        $written += $replaced;
        // Membership/capability publication is bound to the captured source revision. Definition
        // capture retains source locks; these current fences also reject a stale graph/classification.
        foreach ($roots as $key => $revision) {
            if ((string) $this->maintenanceQueries->lockedAuditRevision($key) !== $revision) {
                throw new OperationFailed('freshness.source_changed');
            }
        }

        if (MaintenanceAction::Check !== $action) {
            $ordering = $this->candidateOrderPreparation;
            foreach (array_keys($roots) as $key) {
                $ordering->rebuild(substr($key, 1), $window, $state);
            }
        }

        $candidate = $this->candidateCoverage->describe($root, $window);

        return [
            'complete' => true,
            'source_valid' => true,
            'clean' => MaintenanceAction::Check !== $action || 0 === $discrepancies,
            'candidate_ready' => $candidate['ready'],
            'candidate' => $candidate,
            'discrepancies_found' => $discrepancies,
            'derived_units_written' => $written,
            'checked_collections' => \count($roots),
            'checked_contents' => \count($owners),
            'checked_rules' => $units,
            'classification_cache' => $this->collectionReadMetadata->mode()->value,
            'classification_checked' => $this->classificationEnabled($action),
            'coverage' => 'all authored descendants and enabled complete-member collection periods; finite general-cache window; relative definitions validated without inventing an anchor',
        ];
    }

    /** @param array<string,string> $roots
     * @return array{int,int}
     */
    private function classifications(array $roots, MaintenanceAction $action, ReadFreshnessState $state): array
    {
        if (!$this->classificationEnabled($action)) {
            return [0, 0];
        }
        $discrepancies = $written = 0;
        $metadata = $this->collectionReadMetadata;
        $source = $this->collectionClassification;
        foreach (array_keys($roots) as $key) {
            $id = substr($key, 1);
            $current = $source->read($id);
            $stored = $metadata->load($id, $state);
            $different = $current !== $stored;
            $discrepancies += (int) $different;
            if ($action->shouldWrite($different)) {
                $metadata->publish($id, $current, $state);
                if ($metadata->load($id, $state) !== $current) {
                    throw new OperationFailed('freshness.publication_busy');
                }
                ++$written;
            }
        }

        return [$discrepancies, $written];
    }

    /** Disabled caches are ignored; rebuild-only classification is changed only by an explicit rebuild. */
    private function classificationEnabled(MaintenanceAction $action): bool
    {
        $mode = $this->collectionReadMetadata->mode();

        return ClassificationCacheMode::Disabled !== $mode
            && (ClassificationCacheMode::RebuildOnly !== $mode || MaintenanceAction::Repair !== $action);
    }

    /** @param list<SeriesSnapshot> $snapshots
     *
     * @return array{int,int} Discrepancies, replaced units
     */
    private function units(
        array $snapshots,
        MaintenanceAction $action,
        BulkSeriesDefinitions $definitions,
        SeriesEvaluator $evaluator,
        OccurrenceCache $cache,
        ReadWindow $window,
    ): array {
        $general = $this->general($snapshots, $evaluator);
        if ([] === $general) {
            return [0, 0];
        }
        $loaded = $cache->loadBatch($general);
        $replace = [];
        $discrepancies = 0;
        foreach ($general as $snapshot) {
            $expected = $evaluator->evaluate($snapshot->rule, $snapshot->exceptions, $window);
            $actual = $loaded['r' . $snapshot->seriesKey];
            $different = null === $actual || $cache->slotValues($actual) !== $cache->slotValues($expected);
            $discrepancies += (int) $different;
            if ($action->shouldWrite($different)) {
                $replace[] = [$snapshot, $expected];
            }
        }
        if ([] !== $replace) {
            $captured = array_column($replace, 0);
            $current = $definitions->maintenanceCurrent($captured, $window);
            $cache->replaceBatch(
                array_map(static fn(array $item): array => [$item[0], $current['r' . $item[0]->seriesKey], $item[1]],
                    $replace),
            );
        }

        return [$discrepancies, \count($replace)];
    }

    /** @param list<SeriesSnapshot> $snapshots
     *
     * @return list<SeriesSnapshot>
     */
    private function general(array $snapshots, SeriesEvaluator $evaluator): array
    {
        $ids = array_map(static fn(SeriesSnapshot $snapshot): string => $snapshot->seriesKey, $snapshots);
        $native = $this->maintenanceQueries->nativeRules($ids);
        $native = array_fill_keys(array_map(strval(...), $native), true);
        $general = [];
        foreach ($snapshots as $snapshot) {
            $evaluator->prepare($snapshot->rule);
            if ('relative' !== $snapshot->rule->fields['shape'] && !isset($native[$snapshot->seriesKey])) {
                $general[] = $snapshot;
            }
        }

        return $general;
    }
}

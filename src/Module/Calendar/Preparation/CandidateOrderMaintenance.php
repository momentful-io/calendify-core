<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\MaintenanceQueries;
use Calendify\Core\Module\Calendar\Persistence\RunCacheQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Time\TimeDataVersion;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/** Transactional repair of previously prepared finite windows, batched once per source write.
 * Unprepared or nonstandard environments keep the canonical read path.
 *
 * Source snapshots, provider/cache contracts and transaction metadata compose one supported-write flush.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CandidateOrderMaintenance
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private OperationScope $operationScope,
        private CollectionReadMetadata $collectionReadMetadata,
        private CandidateOrderQueries $candidateOrderQueries,
        private RunCacheQueries $runCacheQueries,
        private CandidateCoverage $candidateCoverage,
        private ReadFreshness $readFreshness,
        private CandidateOrderPreparation $candidateOrderPreparation,
        private RunOccurrencePreparation $runOccurrencePreparation,
        private OccurrenceCache $occurrenceCache,
        private MaintenanceQueries $maintenanceQueries,
        private CollectionClassification $collectionClassification,
        private CalendarMemberships $calendarMembershipsForCompact,
        private RuleQueries $ruleQueries,
        private InstallationGuard $installationGuard,
        private PublicationAccess $publicationAccess,
        private CollectionPeriods $maintenanceCollectionPeriods,
    ) {}

    public function flush(): void
    {
        $operation = $this->operationScope->current();
        if (null === $operation || [] === $operation->candidateChanges) {
            return;
        }
        $coverage = $this->candidateCoverage;
        $environments = [];
        $state = $this->readFreshness->forMaintenance();
        $queries = $this->candidateOrderQueries;
        do {
            $changes = $operation->candidateChanges;
            $operation->candidateChanges = [];
            foreach ($queries->survivingRoots(array_map(strval(...), array_keys($changes))) as $root) {
                $change = $changes[$root];
                $metadata = $change['metadata'];
                $keys = $metadata['providers'] ?? [];
                $environment = $environments[implode(',', $keys)] ??= $coverage->environment($keys);
                if (($metadata['environment'] ?? null) !== $environment) {
                    $this->runCacheQueries->invalidateRootCoverage([$root]);
                    continue;
                }
                $operation->candidateProducing[$root] = true;
                try {
                    $refreshed = $this->refresh($root, $change, $state);
                } catch (InvalidArgumentException $failure) {
                    if (!CandidateOrderPreparation::windowFailure($failure)) {
                        throw $failure;
                    }
                    $this->candidateOrderPreparation->refuseWindow($root, $state, $failure->getMessage());
                    $refreshed = false;
                } finally {
                    unset($operation->candidateProducing[$root]);
                }
                if (!$refreshed) {
                    $this->runCacheQueries->invalidateRootCoverage([$root]);
                    continue;
                }
                // Candidate deltas do not certify source grouping. A genuinely dirty
                // classification is published once by the ordinary final flush,
                // which now retains this independently current candidate header.
            }
            /** @var array<string,mixed> $pending Cache replacement callbacks can enqueue further roots on this same transaction-scoped object. */
            $pending = $operation->candidateChanges;
        } while ([] !== $pending);
    }

    /** @param array{metadata:array<string,mixed>,document:array<string,mixed>,contents:array<string,string>,whole:bool,cacheOnly:bool} $change */
    private function refresh(string $root, array $change, ReadFreshnessState $state): bool
    {
        $metadata = $change['metadata'];
        $window = new ReadWindow(
            CivilDate::fromString($metadata['date_from']),
            CivilDate::fromString($metadata['date_until']),
            new DateTimeImmutable($metadata['utc_from'], new DateTimeZone('UTC')),
            new DateTimeImmutable($metadata['utc_until'], new DateTimeZone('UTC')),
        );
        if ($change['cacheOnly']) {
            $queries = $this->candidateOrderQueries;
            $contents = array_values($change['contents']);
            $metadata['ready'] = !($metadata['building'] ?? false)
                && false === $queries->missingSelection(
                    $contents,
                    [$root],
                    $window,
                );
            $queries->clear($root, $contents);
            $queries->insertNative($root, $window, $contents);
            $queries->insertCached($root, $window, $contents);
            unset($metadata['revision']);
            $this->collectionReadMetadata->publishCandidate($root, $metadata, $state, $change['document']);

            return true;
        }
        if ($change['whole']) {
            (new PreparationAudit(
                seriesEvaluator: $this->seriesEvaluator,
                seriesDefinitions: $this->seriesDefinitions,
                connection: $this->connection,
                operationScope: $this->operationScope,
                occurrenceCache: $this->occurrenceCache,
                maintenanceQueries: $this->maintenanceQueries,
                candidateOrderPreparation: $this->candidateOrderPreparation,
                candidateCoverage: $this->candidateCoverage,
                collectionReadMetadata: $this->collectionReadMetadata,
                collectionClassification: $this->collectionClassification,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
                ruleQueries: $this->ruleQueries,
                installationGuard: $this->installationGuard,
                publicationAccess: $this->publicationAccess,
                maintenanceCollectionPeriods: $this->maintenanceCollectionPeriods,
            ))->run($root, $window, MaintenanceAction::Repair, $state, (new TimeDataVersion())->current());

            return true;
        }

        return $this->refreshContents(
            root: $root,
            metadata: $metadata,
            contents: array_values($change['contents']),
            window: $window,
            state: $state,
            document: $change['document'],
        );
    }

    /** @param array<string,mixed> $metadata
     * @param list<string> $contents
     * @param array<string,mixed> $document
     */
    private function refreshContents(
        string $root,
        array $metadata,
        array $contents,
        ReadWindow $window,
        ReadFreshnessState $state,
        array $document,
    ): bool {
        $queries = $this->candidateOrderQueries;
        $kind = $queries->changedKind($contents);
        if ((bool) $kind['custom_rules'] || false !== $queries->unsupportedPlacement($root, $contents)) {
            return false;
        }
        $metadata['relative'] = $metadata['relative'] || (bool) $kind['relative_rules'];
        $metadata['providers'] = array_values(
            array_unique(
                [
                    ...$metadata['providers'] ?? [],
                    ...array_filter([FixedRuleProvider::KEY, RelativeRuleProvider::KEY, RecurrenceRuleProvider::KEY],
                        static fn(string $key): bool => (bool) $kind[substr($key, 10) . '_rules']),
                ],
            ),
        );
        // flush() validated the captured environment before touching these facts. The
        // changed rule can introduce a provider; bind the completed delta to that set.
        $metadata['environment'] = $this->candidateCoverage->environment($metadata['providers']);
        $this->candidateOrderPreparation->series($contents, $window);
        $queries->clear($root, $contents);
        // Existing run-unit coverage describes the whole immutable start. Preserve that protocol.
        $runRows = $this->runOccurrencePreparation->rebuild(
            $root,
            $window,
            $contents,
            $metadata['providers'],
            availableOnly: $metadata['building'] ?? false,
        );
        if ($runRows < 0) {
            $this->runCacheQueries->invalidateRootCoverage([$root]);
        }
        $queries->insertNative($root, $window, $contents);
        $queries->insertCached($root, $window, $contents);
        $metadata['ready'] = $runRows >= 0 && !($metadata['building'] ?? false);
        $metadata['runs_ready'] = $metadata['ready'];
        unset($metadata['revision']);
        $this->collectionReadMetadata->publishCandidate($root, $metadata, $state, $document);

        return true;
    }
}

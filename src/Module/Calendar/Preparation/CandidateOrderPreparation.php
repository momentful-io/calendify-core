<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshnessState;
use Calendify\Core\Module\Calendar\Persistence\CacheQueries;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\MaintenanceQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Time\TimeDataVersion;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Symfony\Component\Clock\NativeClock;

/** Finite root ordering references existing native rules and existing general cache facts.
 * The canonical series producer and its current/cache/provider values form one preparation operation.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CandidateOrderPreparation
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private RuleRegistry $providers,
        private CollectionReadMetadata $collectionReadMetadata,
        private CandidateOrderQueries $candidateOrderQueries,
        private CollectionClassification $collectionClassification,
        private RunOccurrencePreparation $runOccurrencePreparation,
        private CandidateCoverage $candidateCoverage,
        private ReadFreshness $readFreshness,
        private PublicationReadRows $publicationReadRowsForCompact,
        private MaintenanceQueries $maintenanceQueries,
        private RuleQueries $ruleQueries,
        private InstallationGuard $installationGuard,
        private PublicationAccess $publicationAccess,
        private CacheQueries $cacheQueries,
        private CandidateChangeCapture $candidateChangeCapture,
    ) {}

    /** A valid rule may reject an ambiguous/nonexistent clock only in the wider
     * preparation window. That optional work must not reject an otherwise valid write/read.
     */
    public static function windowFailure(InvalidArgumentException $failure): bool
    {
        return \in_array($failure->getMessage(), ['time.gap', 'time.ambiguous', 'time.invalid_bounds'], true);
    }

    /** An eligible empty root starts ready inside its creation transaction. */
    public function initialize(string $root, DateTimeImmutable $now): void
    {
        $metadata = $this->collectionReadMetadata;
        if (ClassificationCacheMode::OnWrite !== $metadata->mode()) {
            return;
        }
        $state = $this->readFreshness->forMaintenance();
        $metadata->publish($root, $this->collectionClassification->read($root, current: true), $state);
        $this->rebuild($root, self::ordinaryWindow($now), $state);
    }

    /** Called inside explicit maintenance or supported write transaction, never an ordinary read.
     * @return array<string,mixed>
     */
    public function rebuild(
        string $root,
        ReadWindow $window,
        ReadFreshnessState $state,
        bool $prepareRuns = true,
    ): array {
        if (ClassificationCacheMode::OnWrite !== $this->collectionReadMetadata->mode()) {
            return ['candidate_ready' => false, 'ordering_rows_written' => 0];
        }
        $queries = $this->candidateOrderQueries;
        $classification = $this->collectionReadMetadata->load($root, $state)
            ?? $this->collectionClassification->read($root, current: true);
        $kind = $queries->sourceKind($root);
        $providerKeys = array_values(array_filter([FixedRuleProvider::KEY, RelativeRuleProvider::KEY, RecurrenceRuleProvider::KEY],
            static fn(string $key): bool => (bool) $kind[substr($key, 10) . '_rules']));
        $ready = $classification['direct'] && !(bool) $kind['custom_rules']
            && ($this->providers->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY
            && false === $queries->missingSeries(
                $root,
                $window,
                $this->providers->preparationIdentity((new TimeDataVersion())->current()),
            );
        $queries->clear($root);
        $written = 0;
        if ($ready) {
            if ($prepareRuns) {
                $this->runOccurrencePreparation->rebuild($root, $window, providerKeys: $providerKeys);
            }
            $written += (int) $queries->insertNative($root, $window);
            $written += (int) $queries->insertCached($root, $window);
        }
        $metadata = [
            'ready' => $ready,
            'runs_ready' => $ready,
            'relative' => (bool) $kind['relative_rules'],
            'providers' => $providerKeys,
            'date_from' => (string) $window->dateFrom,
            'date_until' => (string) $window->dateUntil,
            'utc_from' => $window->utcFrom->format('Y-m-d H:i:s.u'),
            'utc_until' => $window->utcUntil->format('Y-m-d H:i:s.u'),
            'environment' => $this->candidateCoverage->environment($providerKeys),
        ];
        $this->collectionReadMetadata->publishCandidate($root, $metadata, $state);

        return ['candidate_ready' => $ready, 'ordering_rows_written' => $written];
    }

    /** Stable ordinary coverage: previous month through the next four month starts,
     * with UTC margins for supported viewer offsets. Historical/outside requests keep fallback.
     */
    public static function ordinaryWindow(DateTimeImmutable $now): ReadWindow
    {
        $month = new DateTimeImmutable($now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-01') . 'T00:00:00Z');
        $from = $month->modify('-1 month');
        $until = $month->modify('+4 months');

        return new ReadWindow(
            CivilDate::fromString($from->format('Y-m-d')),
            CivilDate::fromString($until->format('Y-m-d')), $from->modify('-1 day'), $until->modify('+1 day'),
        );
    }

    public function refuseWindow(string $root, ReadFreshnessState $state, string $reason): void
    {
        $row = $this->candidateOrderQueries->metadata([$root], current: true)[0] ?? null;
        $candidate = null === $row || null === $row['metadata']
            ? null
            : (json_decode(
                (string) $row['metadata'],
                true,
                16,
                \JSON_THROW_ON_ERROR,
            )['candidate'] ?? null);
        if (!\is_array($candidate)) {
            return;
        }
        unset($candidate['revision']);
        $candidate = array_replace($candidate, [
            'ready' => false,
            'runs_ready' => false,
            'building' => false,
            'disposition' => 'unavailable',
            'reason' => $reason,
        ]);
        $this->collectionReadMetadata->publishCandidate($root, $candidate, $state);
    }

    /** Reuse the canonical series producer for a bounded changed/missing owner set.
     * @param list<string> $contents
     */
    public function series(array $contents, ReadWindow $window): void
    {
        $evaluator = $this->seriesEvaluator;
        $definitions = new BulkSeriesDefinitions(
            connection: $this->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
        );
        $cache = new OccurrenceCache(
            connection: $this->connection,
            clock: new NativeClock(),
            cacheQueries: $this->cacheQueries,
            candidateChangeCapture: $this->candidateChangeCapture,
        );
        foreach (array_chunk($contents, 500) as $ids) {
            $owners = array_values(
                array_filter(
                    $this->publicationReadRowsForCompact->load($ids),
                    static fn(array $row): bool => 'content' === $row['kind'],
                ),
            );
            foreach ($definitions->batches($owners, (new TimeDataVersion())->current(), $window) as $snapshots) {
                $native = array_fill_keys(
                    array_map(
                        strval(...),
                        $this->maintenanceQueries->nativeRules(
                            array_map(static fn($snapshot): string => $snapshot->seriesKey, $snapshots),
                        ),
                    ),
                    true,
                );
                $general = array_values(
                    array_filter(
                        $snapshots,
                        static fn($snapshot): bool => 'relative' !== $snapshot->rule->fields['shape']
                            && !isset($native[$snapshot->seriesKey]),
                    ),
                );
                if ([] === $general) {
                    continue;
                }
                $current = $definitions->maintenanceCurrent($general, $window);
                $cache->replaceBatch(
                    array_map(
                        static fn($snapshot): array => [
                            $snapshot,
                            $current['r' . $snapshot->seriesKey],
                            $evaluator->evaluate($snapshot->rule, $snapshot->exceptions, $window),
                        ],
                        $general,
                    ),
                );
            }
        }
    }
}

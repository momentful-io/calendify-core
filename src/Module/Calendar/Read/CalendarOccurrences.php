<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Type\ScheduleType;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Cache\OccurrenceCache;
use Calendify\Core\Module\Calendar\Fixed\FixedCalendarPreparation;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\ExportSelection;
use Calendify\Core\Module\Calendar\Page\IndexedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\ExportScopeQueries;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Preparation\CandidateRecovery;
use Calendify\Core\Module\Calendar\Source\CalendarDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentsUnavailable;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Read\SearchDocumentRecovery;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Generator;
use LogicException;
use Psr\Clock\ClockInterface;

/** Complete finite-window temporal evaluation, independent of presentation ordering and hydration.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CalendarOccurrences implements CalendarReadSource
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private ClockInterface $clock,
        private RuleRegistry $providers,
        private OperationScope $operationScope,
        private ReadFreshness $readFreshness,
        private Transactions $transactionManager,
        private ExportScopeQueries $exportScopeQueries,
        private OccurrenceCache $occurrenceCache,
        private SearchDocumentRecovery $searchDocumentRecovery,
        private CandidateRecovery $candidateRecovery,
        private IndexedOccurrenceSelection $indexedOccurrenceSelection,
        private FixedCalendarPreparation $fixedCalendarPreparation,
        private InstallationGuard $installationGuard,
        private PublicationAccess $publicationAccess,
        private RoleGrants $roleGrants,
        private FreshnessQueries $freshnessQueries,
        private RuleQueries $ruleQueries,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private CalendarMemberships $calendarMembershipsForCompact,
        private CollectionPeriods $collectionPeriods,
        private ReadLimits $readLimits = new ReadLimits(),
        private bool $prepareFixed = true,
        private ?ReadPolicy $policies = null,
        private bool $contentRoot = false,
    ) {}

    /** Same current source/cache/time pipeline; an individual content root needs no membership. */
    public function forContent(): self
    {
        return new self(
            seriesEvaluator: $this->seriesEvaluator,
            seriesDefinitions: $this->seriesDefinitions,
            connection: $this->connection,
            clock: $this->clock,
            providers: $this->providers,
            operationScope: $this->operationScope,
            readFreshness: $this->readFreshness,
            transactionManager: $this->transactionManager,
            exportScopeQueries: $this->exportScopeQueries,
            occurrenceCache: $this->occurrenceCache,
            searchDocumentRecovery: $this->searchDocumentRecovery,
            candidateRecovery: $this->candidateRecovery,
            indexedOccurrenceSelection: $this->indexedOccurrenceSelection,
            fixedCalendarPreparation: $this->fixedCalendarPreparation,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
            roleGrants: $this->roleGrants,
            freshnessQueries: $this->freshnessQueries,
            ruleQueries: $this->ruleQueries,
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
            collectionPeriods: $this->collectionPeriods,
            readLimits: $this->readLimits,
            prepareFixed: false,
            policies: $this->policies,
            contentRoot: true,
        );
    }

    /** @return array{OccurrenceQuery,DateTimeImmutable,?CalendarPreparationScope} */
    public function prepareQuery(?AuthenticatedAccount $actor, Identity $root, OccurrenceQuery $query): array
    {
        $now = $this->clock->now();
        if ('' === $query->text && !$query->collectionWindow && 'auto' !== $query->filters->temporal) {
            return [$query, $now, null];
        }
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }
        $work = function () use ($actor, $root, $query, $now): array {
            $freshness = $this->readFreshness->acquire($this->policies);
            if ('' !== $query->text) {
                $freshness = $freshness->withPolicy($freshness->view()->forSearch());
            }
            $admission = CalendarPreparationScope::admit(
                connection: $this->connection,
                actor: $actor,
                root: $root,
                freshness: $freshness,
                publicationAccess: $this->publicationAccess,
                roleGrants: $this->roleGrants,
                freshnessQueries: $this->freshnessQueries,
                occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
                contentRoot: $this->contentRoot,
                deferMetadata: $query->requiresSelection(),
            );
            $period = $query->collectionWindow || 'auto' === $query->filters->temporal
                ? ($this->collectionPeriods)->view(
                    (string) $admission->root['id'],
                    (string) $admission->root['access_version'],
                    $freshness->view(),
                ) : null;

            return [$this->resolveQuery($query, $period, $now), $now, $admission];
        };

        return $this->connection->isTransactionActive() ? $work() : $this->display($actor, $work);
    }

    private function resolveQuery(
        OccurrenceQuery $query,
        ?CollectionPeriod $period,
        DateTimeImmutable $now,
    ): OccurrenceQuery {
        $resolved = $query->collectionWindow ? $query->resolveCollectionWindow(
            $period,
            $now,
            $this->readLimits->maxWindowDays,
            $this->readLimits->defaultWindowDays,
        ) : $query;
        if ('auto' !== $resolved->filters->temporal) {
            return $resolved;
        }

        return $resolved->withFilters(
            $resolved->filters->withTemporal($period?->activeAt($now, $query->timezone) ? 'not_past' : 'all'),
        );
    }

    /** @template T
     * @param Closure():T $read
     *
     * @return T
     */
    public function display(?AuthenticatedAccount $actor, Closure $read): mixed
    {
        if (null !== $this->operationScope->current()) {
            return $read();
        }
        $requests = [];
        for ($attempt = 0; ; ++$attempt) {
            try {
                $result = $this->transactionManager->read(function () use ($read, &$requests): mixed {
                    $result = $read();
                    $operation = $this->operationScope->current() ?? throw new LogicException(
                        'transaction.metadata_missing',
                    );
                    $requests = $operation->candidateRecovery;

                    return $result;
                });
                break;
            } catch (SearchDocumentsUnavailable $missing) {
                if ($attempt >= 1) {
                    throw new OperationFailed(
                        'evaluation.incomplete',
                        previous: $missing,
                        failureKind: FailureKind::Incomplete,
                        failureCode: 'evaluation.incomplete',
                    );
                }
                $this->searchDocumentRecovery->repair($actor, $missing);
            }
        }
        if ([] !== $requests) {
            $this->candidateRecovery->advance($actor, $requests, $this->policies);
        }

        return $result;
    }

    /** @return list<TemporalOccurrence> Exhaustive authorized time-only result; no success page/cursor or display fields */
    public function read(?AuthenticatedAccount $actor, Identity $root, ReadWindow $window): array
    {
        return $this->consume(
            $actor,
            $root,
            $window,
            static fn(CalendarReadSnapshot $snapshot): array => $snapshot->occurrences,
            false,
        );
    }

    /**
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     * @internal core page composition, executed within the current authorized autocommit operation
     *
     * @template T
     *
     */
    public function consume(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadWindow $window,
        Closure $consume,
        bool $captureContext = true,
        ?CalendarPageRequest $page = null,
        ?CalendarPreparationScope $admission = null,
    ): mixed {
        $page?->requireWindow($window);
        $maximum = $page?->exportProjection ? max(
            $this->readLimits->maxWindowDays,
            $window->dateFrom->daysUntil($window->dateUntil),
        ) : $this->readLimits->maxWindowDays;
        $window = new ReadWindow($window->dateFrom, $window->dateUntil, $window->utcFrom, $window->utcUntil, $maximum);
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }

        return $this->readSource($actor, $root, $window, $consume, $captureContext, $page, $admission);
    }

    /**
     * @template T
     *
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     */
    private function readSource(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadWindow $window,
        Closure $consume,
        bool $captureContext,
        ?CalendarPageRequest $page,
        ?CalendarPreparationScope $admission,
    ): mixed {
        $policy = $this->policies ?? $this->readFreshness->configuration();
        $definitions = new BulkSeriesDefinitions(
            connection: $this->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
            temporalOnly: !$policy->checks->source(),
        );
        $cache = $this->occurrenceCache;

        return $this->display(
            $actor,
            fn(): mixed => $this->consumeCurrent(
                $actor,
                $root,
                $window,
                $definitions,
                $cache,
                $consume,
                $captureContext,
                $page,
                $admission,
            ),
        );
    }

    /**
     * Select and consume current authorized temporal values without opening a read transaction.
     *
     * @template T
     *
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     */
    private function consumeCurrent(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadWindow $window,
        BulkSeriesDefinitions $definitions,
        OccurrenceCache $cache,
        Closure $consume,
        bool $captureContext,
        ?CalendarPageRequest $page,
        ?CalendarPreparationScope $admission,
    ): mixed {
        $page?->readGuard?->__invoke();
        $page?->exportSelection?->reset();
        $admission ??= CalendarPreparationScope::admit(
            connection: $this->connection,
            actor: $actor,
            root: $root,
            freshness: ($this->readFreshness)->acquire($this->policies),
            publicationAccess: $this->publicationAccess,
            roleGrants: $this->roleGrants,
            freshnessQueries: $this->freshnessQueries,
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            contentRoot: $this->contentRoot,
        );
        if ($this->prepareFixed && $captureContext && null !== $page
            && ($this->providers->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            === RuleRegistry::FIXED_PREPARATION_IDENTITY) {
            $prepared = $this->preparedPage($actor, $root, $definitions, $cache, $consume, $page, $admission);
            if (null !== $prepared) {
                return $prepared[0];
            }
        }
        [$output, $context] = $this->readSnapshot(
            $actor,
            $root,
            $window,
            $definitions,
            $cache,
            $captureContext,
            $admission,
            export: $page?->exportSelection,
            now: $page?->now,
        );

        return $consume(
            new CalendarReadSnapshot($output, $context, $this->connection, now: $page->now ?? $this->clock->now()),
        );
    }

    /**
     * @template T
     *
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return array{T}|null
     */
    private function preparedPage(
        ?AuthenticatedAccount $actor,
        Identity $root,
        BulkSeriesDefinitions $definitions,
        OccurrenceCache $cache,
        Closure $consume,
        CalendarPageRequest $page,
        CalendarPreparationScope $admission,
    ): ?array {
        if (!$this->contentRoot) {
            $indexed = $this->indexedOccurrenceSelection->fromRoot($admission, $page);
            if (null !== $indexed) {
                return [$consume($indexed)];
            }
        }

        $general = function () use ($actor, $root, $definitions, $cache, $page, $admission): CalendarReadSnapshot {
            [$output, $context] = $this->readSnapshot(
                $actor,
                $root,
                $page->window->evaluation,
                $definitions,
                $cache,
                true,
                $admission,
                true,
                $page->exportSelection,
                $page->now,
            );

            return new CalendarReadSnapshot($output, $context, $this->connection);
        };
        $snapshot = $this->fixedCalendarPreparation->snapshot(
            $admission,
            $page,
            $general,
        );
        if (null === $snapshot) {
            return null;
        }
        $result = $consume(
            new CalendarReadSnapshot(
                $snapshot->occurrences,
                $snapshot->context,
                $snapshot->connection,
                $snapshot->selectedPage,
                $page->now ?? $this->clock->now(),
                $snapshot->fixedOriginals,
            ),
        );

        return [$result];
    }

    /**
     * @return array{list<TemporalOccurrence>, CalendarReadContext}
     */
    private function readSnapshot(
        ?AuthenticatedAccount $actor,
        Identity $root,
        ReadWindow $window,
        BulkSeriesDefinitions $definitions,
        OccurrenceCache $cache,
        bool $captureContext,
        CalendarPreparationScope $admission,
        bool $deferFixedDirect = false,
        ?ExportSelection $export = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $freshness = $admission->freshness;
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            metadataConnection: $this->connection,
            sourceContext: $freshness->pagination->capturesSource(),
            policies: $freshness->view(),
        );
        $seen = [];
        $output = [];
        $timeVersion = null;
        foreach (
            (new CalendarDiscovery(
                connection: $this->connection,
                publicationAccess: $this->publicationAccess,
                calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
                roleGrants: $this->roleGrants,
                deferFixedDirect: $deferFixedDirect,
                contentRoot: $this->contentRoot,
            ))->batches($actor, $root, $captureContext ? $context : null, $admission) as $reasons
        ) {
            $timeVersion ??= $this->installationGuard->checkTemporal();
            $owners = $this->uniqueOwners($reasons, $seen);
            foreach ($definitions->batches($owners, $timeVersion, $window) as $snapshots) {
                if ($captureContext) {
                    foreach ($snapshots as $snapshot) {
                        $context->unit($snapshot);
                    }
                }
                if (null !== $export) {
                    $part = new CalendarReadSnapshot([], $context, $this->connection, now: $now);
                    $export->offer($part, $this->exportBatch($snapshots, $cache, $freshness->checks->derived()));
                } else {
                    array_push($output, ...$this->readBatch($snapshots, $cache, $freshness->checks->derived()));
                }
            }
        }
        if (null === $timeVersion) {
            $timeVersion = $this->installationGuard->checkTemporal();
        }
        if ($captureContext) {
            $context->append('time-data', [$timeVersion]);
        }

        return [$export?->items() ?? $output, $context];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, true> $seen
     *
     * @return list<array<string, mixed>>
     */
    private function uniqueOwners(array $rows, array &$seen): array
    {
        $owners = [];
        foreach ($rows as $row) {
            $key = 'p' . $row['id'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $owners[] = $row;
            }
        }

        return $owners;
    }

    /** Independent derived verification retains its complete oracle; ordinary exports stream canonical slots.
     * @param list<SeriesSnapshot> $snapshots
     *
     * @return Generator<int,TemporalOccurrence>
     */
    private function exportBatch(array $snapshots, OccurrenceCache $cache, bool $verify): Generator
    {
        if ($verify) {
            yield from $this->readBatch($snapshots, $cache, true);

            return;
        }
        $evaluator = $this->seriesEvaluator;
        foreach ($snapshots as $snapshot) {
            foreach ($evaluator->iterate($snapshot->rule, $snapshot->exceptions, $snapshot->window) as $slot) {
                yield new TemporalOccurrence(
                    SelectionTarget::occurrence($snapshot->rule->content, $snapshot->rule->series, $slot->originalKey),
                    $slot->time,
                );
            }
        }
    }

    /**
     * @param list<SeriesSnapshot> $snapshots
     *
     * @return list<TemporalOccurrence>
     */
    private function readBatch(array $snapshots, OccurrenceCache $cache, bool $verify): array
    {
        $cached = $cache->loadBatch($snapshots);
        if ($verify) {
            $cached = $cache->verifyBatch($snapshots, $cached, $this->seriesEvaluator);
        }
        $output = [];
        foreach ($snapshots as $snapshot) {
            $slots = $cached['r' . $snapshot->seriesKey] ?? $this->seriesEvaluator->evaluate(
                $snapshot->rule,
                $snapshot->exceptions,
                $snapshot->window,
            );
            foreach ($slots as $slot) {
                $target = SelectionTarget::occurrence(
                    $snapshot->rule->content,
                    $snapshot->rule->series,
                    $slot->originalKey,
                );
                $output[] = new TemporalOccurrence($target, $slot->time);
            }
        }

        return $output;
    }

    /** @return array{kind:string,type:string,bounds:array{string,string}|null,now:DateTimeImmutable} */
    public function exportScope(
        ?AuthenticatedAccount $actor,
        Identity $root,
        string $timezone,
        bool $sourceScope,
        bool $rolling,
        ?Closure $guard = null,
    ): array {
        $now = $this->clock->now();

        $work = function () use ($actor, $root, $timezone, $sourceScope, $rolling, $now, $guard): array {
            $guard?->__invoke();
            $freshness = $this->readFreshness->acquire($this->policies);
            $admission = CalendarPreparationScope::admit(
                connection: $this->connection,
                actor: $actor,
                root: $root,
                freshness: $freshness,
                publicationAccess: $this->publicationAccess,
                roleGrants: $this->roleGrants,
                freshnessQueries: $this->freshnessQueries,
                occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
                contentRoot: $this->contentRoot,
            );
            $metadata = $admission->root;
            $bounds = null;
            if ($sourceScope || ($rolling && ScheduleType::KEY === $metadata['type_key'])) {
                $bounds = 'content' === $metadata['kind']
                    ? $this->contentBounds(
                        (string) $metadata['id'],
                        $timezone,
                        $now,
                    )
                    : ($this->collectionPeriods)
                        ->view((string) $metadata['id'], (string) $metadata['access_version'], $freshness->view())
                        ?->viewerBounds($timezone);
            }

            return [
                'kind' => (string) $metadata['kind'],
                'type' => (string) $metadata['type_key'],
                'bounds' => $bounds,
                'now' => $now,
            ];
        };

        return $this->connection->isTransactionActive() ? $work() : ($this->transactionManager)->read($work);
    }

    /** Only fixed authored items have a finite implicit envelope here; other providers need explicit dates.
     * @return array{string,string}|null
     */
    private function contentBounds(string $content, string $timezone, DateTimeImmutable $now): ?array
    {
        $row = $this->exportScopeQueries->bounds($content);
        if (0 !== (int) $row['unsupported']) {
            return null;
        }
        if (0 === (int) $row['facts']) {
            $date = CivilDate::fromString($now->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));

            return [(string) $date, (string) $date->plusDays(1)];
        }

        return (new CollectionPeriod(
            true, $row['date_from'], $row['date_until'], $row['utc_from'], $row['utc_until'],
        ))->viewerBounds($timezone);
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Calendar\Cache\ReadPreparationAssurance;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarPageSelection;
use Calendify\Core\Module\Calendar\Page\FixedOccurrenceSelection;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedReadQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * One source admission and ordering pipeline over authoritative temporal rows.
 * Current policy/context stay caller-local; temporal preparation never does.
 * The canonical evaluator remains the fallback for general shapes and exceptions.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class FixedCalendarPreparation
{
    public function __construct(
        private Connection $connection,
        private RuleRegistry $providers,
        private FixedReadQueries $fixedReadQueries,
        private CollectionReadMetadata $collectionReadMetadata,
        private DirectPublicationPolicy $directPublicationPolicy,
        private ReadFreshness $readFreshness,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
    ) {}

    /**
     * @param (Closure():?CalendarReadSnapshot)|null $general Complete canonical remainder, or null while its coverage is missing
     */
    public function snapshot(
        CalendarPreparationScope $admission,
        CalendarPageRequest $page,
        ?Closure $general = null,
    ): ?CalendarReadSnapshot {
        $parent = (string) $admission->root['id'];
        $policy = $this->nativePolicy($admission);
        if (null === $policy) {
            return null;
        }
        $queries = $this->fixedReadQueries;
        $where = $queries->rootPredicate($policy['predicate']);
        $classification = $policy['classification'];
        $supported = $classification['direct'] && $classification['fixed'];
        $extra = null;
        $hasRules = $classification['rules'];
        if (!$supported) {
            $extra = $general?->__invoke();
            if (null === $extra) {
                return null;
            }
            $hasRules = false !== $queries->hasFixedRules($where, $parent);
            if (!$hasRules) {
                return $extra;
            }
        }
        if ($hasRules) {
            $this->providers->requireFixedReader();
        }
        $context = $this->context($admission);
        $this->retainExtra($context, $extra, $page->exportProjection);
        $fixedOriginals = $supported && $page->exportProjection;
        $currentPolicy = $this->currentPolicy($admission);
        $workRows = $classification['workRows'] ?? 0;
        $scope = new PreparedFixedScope(
            connection: $this->connection,
            id: $parent,
            account: $admission->account,
            policy: $currentPolicy,
            publicationAccess: $this->publicationAccess,
            fixedReadQueries: $this->fixedReadQueries,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            sourcePredicate: $queries->sourcePredicate($policy['predicate'], $supported),
            preferTemporalMembership: $workRows >= 1024,
            metadataContext: $context,
            useMemberLeadingUtc: $queries->preferMemberLeadingUtc($workRows, $page->completeWindow),
            exportProjection: $page->exportProjection,
        );

        return $this->select($scope, $context, $policy['publishers'], $extra, $page, $fixedOriginals);
    }

    /** Native source eligibility and actor-local policy. Strict cursors retain canonical dependency traversal.
     * @return array{predicate:string,publishers:list<string>,classification:array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int}}|null
     */
    private function nativePolicy(CalendarPreparationScope $admission): ?array
    {
        // A different actor-independent digest representation could disclose hidden shape changes.
        if (PaginationPolicy::StrictRestart === $admission->freshness->pagination) {
            return null;
        }
        $assurance = new ReadPreparationAssurance($this->collectionReadMetadata, $admission->freshness);

        return $this->directPublicationPolicy->admit(
            (string) $admission->root['id'],
            $admission->account,
            $admission->scope,
            $assurance,
        );
    }

    private function context(CalendarPreparationScope $admission): CalendarReadContext
    {
        $context = $admission->context;

        $context->append('source', ['authoritative-fixed/4']);
        $context->appendDigest('fixed-environment', $this->readFreshness->environment($this->providers));

        return $context;
    }

    private function retainExtra(CalendarReadContext $context, ?CalendarReadSnapshot $extra, bool $export): void
    {
        if (null === $extra || !$export) {
            return;
        }
        $extra->context->prepareMetadata(
            array_map(static fn($item): Identity => $item->target->publication, $extra->occurrences),
        );
        $rows = array_map(fn($item): array => $extra->context->metadata($item->target->publication),
            $extra->occurrences,
        );
        $context->preparedMetadata($rows, $extra->context->publishers());
    }

    private function currentPolicy(CalendarPreparationScope $admission): PublicationReadScope
    {
        return $admission->scope;
    }

    /** @param list<string> $publishers
     */
    private function select(
        PreparedFixedScope $scope,
        CalendarReadContext $context,
        array $publishers,
        ?CalendarReadSnapshot $extra,
        CalendarPageRequest $page,
        bool $fixedOriginals,
    ): CalendarReadSnapshot {
        $ordered = new FixedOccurrenceSelection(
            new FixedRuleIterator(
                connection: $this->connection,
                prepared: $scope,
                fixedReadQueries: $this->fixedReadQueries,
                bulk: $page->completeWindow,
                descending: $page->exportSelection->rollingFeed ?? false,
                pageSize: $page->size,
            ),
        );
        $exceptions = $extra->occurrences ?? [];
        $selected = null;
        $occurrences = [];
        if ($page->completeWindow) {
            if (null !== $page->exportSelection) {
                $page->exportSelection->reset();
                $snapshot = new CalendarReadSnapshot([], $context, $this->connection, now: $page->now);
                $page->exportSelection->offer(
                    $snapshot,
                    $ordered->completeItems($exceptions, $page->window, $page->exportSelection),
                );
                $occurrences = $page->exportSelection->items();
            } else {
                $occurrences = $ordered->complete($exceptions, $page->window);
            }
        } else {
            $selection = new CalendarPageSelection($page->size);
            $selection->offer($ordered->candidates($exceptions, $page->window, $page->continuation, $page->size));
            $selected = $selection->finish();
        }
        $context->preparedMetadata([], [...$publishers, ...($extra?->context->publishers() ?? [])]);
        // General exceptions keep their existing metadata admission path. Pure native
        // candidates were already admitted and captured by the iterator.
        if (null !== $extra) {
            foreach (array_chunk($selected[0] ?? $occurrences, 500) as $batch) {
                $rows = $scope->pageMetadata($batch);
                $context->preparedMetadata($rows, array_map(strval(...), array_column($rows, 'publisher_id')));
            }
        }

        return new CalendarReadSnapshot(
            $occurrences,
            $context,
            $this->connection,
            $selected,
            fixedOriginals: $fixedOriginals,
        );
    }

    public function history(
        CalendarPreparationScope $admission,
        OccurrenceHistoryQuery $query,
        ?OccurrenceContinuation $continuation,
        DateTimeZone $zone,
    ): ?CalendarReadSnapshot {
        if (PaginationPolicy::StrictRestart === $admission->freshness->pagination
            || ($this->providers->preparationVersions()[FixedRuleProvider::KEY][0] ?? null)
            !== RuleRegistry::FIXED_PREPARATION_IDENTITY) {
            return null;
        }
        $parent = (string) $admission->root['id'];
        $assurance = new ReadPreparationAssurance($this->collectionReadMetadata, $admission->freshness);
        $policy = $this->directPublicationPolicy->admit($parent, $admission->account, $admission->scope, $assurance);
        if (null === $policy || !$policy['classification']['direct'] || !$policy['classification']['fixed']) {
            return null;
        }
        $scope = new PreparedFixedScope(
            connection: $this->connection,
            id: $parent,
            account: $admission->account,
            policy: $this->currentPolicy(
                $admission,
            ),
            publicationAccess: $this->publicationAccess,
            fixedReadQueries: $this->fixedReadQueries,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            sourcePredicate: $policy['predicate'],
            preferTemporalMembership: ($policy['classification']['workRows'] ?? 0) >= 1024,
        );
        $selected = $this->historySelection(
            new FixedRuleIterator(
                connection: $this->connection,
                prepared: $scope,
                fixedReadQueries: $this->fixedReadQueries,
            ),
            $query,
            $continuation,
            $zone,
        );
        $context = $this->context($admission);
        $rows = $scope->pageMetadata($selected[0]);
        $context->preparedMetadata(
            $rows,
            array_values(
                array_unique([...$policy['publishers'], ...array_map(strval(...), array_column($rows, 'publisher_id'))]),
            ),
        );

        return new CalendarReadSnapshot([],
            $context,
            $this->connection,
            $selected,
            new DateTimeImmutable($query->asOf ?? throw new LogicException('reader.history_cutoff_required')));
    }

    /** Each native stream contributes at most size+1 admitted candidates; the common heap merges them.
     *
     * @return array{list<TemporalOccurrence>,?OccurrenceOrderKey}
     */
    private function historySelection(
        FixedRuleIterator $iterator,
        OccurrenceHistoryQuery $query,
        ?OccurrenceContinuation $continuation,
        DateTimeZone $zone,
    ): array {
        $now = new DateTimeImmutable($query->asOf ?? throw new LogicException('reader.history_cutoff_required'));
        $ascending = null !== $query->before;
        $resume = $this->historyResume($continuation);
        $selection = new CalendarPageSelection($query->pageSize, !$ascending);
        $order = new ViewerOrder($zone);
        foreach ([false, true] as $zoned) {
            $until = $zoned ? $now->format('Y-m-d H:i:s.u') : $now->setTimezone($zone)->format('Y-m-d');
            $count = 0;
            foreach ($iterator->history($zoned, $until, $ascending, $resume) as [$content, $series, $slot]) {
                $target = SelectionTarget::occurrence(
                    Identity::fromBytes($content),
                    Identity::fromBytes($series),
                    $slot->originalKey,
                );
                $key = OccurrenceOrderKey::create($slot->time, $target, $order);
                if (null !== $continuation
                    && ($ascending
                        ? $key->compare($continuation->after) <= 0
                        : $key->compare(
                            $continuation->after,
                        ) >= 0)) {
                    continue;
                }
                $selection->offer([[$key, new TemporalOccurrence($target, $slot->time)]]);
                if (++$count > $query->pageSize) {
                    break;
                }
            }
        }
        [$page, $more] = $selection->finish();

        return [$ascending ? array_reverse($page) : $page, $more];
    }

    /** Inclusive native frontiers retain skipped civil-date and DATE/UTC identity ties.
     * @return array{date:string,utc:string}|null
     */
    private function historyResume(?OccurrenceContinuation $continuation): ?array
    {
        if (null === $continuation) {
            return null;
        }
        $position = $continuation->after->position();
        $instant = (new DateTimeImmutable('@' . $position['seconds']))->setTimezone(new DateTimeZone('UTC'));

        return [
            'date' => $position['date'],
            'utc' => $instant->format('Y-m-d H:i:s') . '.' . $position['microseconds'],
        ];
    }
}

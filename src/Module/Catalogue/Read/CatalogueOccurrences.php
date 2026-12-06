<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ViewerDays;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarHydration;
use Calendify\Core\Module\Calendar\Page\CalendarOrdering;
use Calendify\Core\Module\Calendar\Page\CalendarPageFilters;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarRanking;
use Calendify\Core\Module\Calendar\Page\PageReadPreparation;
use Calendify\Core\Module\Calendar\Page\PageWindowAdmission;
use Calendify\Core\Module\Calendar\Persistence\CalendarMemberships;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Read\CollectionDiscovery;
use Calendify\Core\Module\Calendar\Read\CollectionReadMembers;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationReadScope;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\OccurrenceSet;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\SignedReadCursor;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Generator;
use LogicException;

/** Finite search calendar composition over the existing identity, graph and temporal primitives.
 * Explicit shared collaborators avoid another authorization, recurrence, ordering or hydration engine.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CatalogueOccurrences
{
    public function __construct(
        private PageReadPreparation $pageReadPreparation,
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private readonly Connection $connection,
        private readonly TypeRegistry $types,
        private readonly SignedReadCursor $cursors,
        private readonly ReadPolicy $readPolicy,
        private readonly OperationAvailability $operationAvailability,
        private readonly ReadFreshness $readFreshness,
        private readonly InstallationGuard $installationGuard,
        private readonly CatalogueQueries $catalogueQueries,
        private readonly CalendarHydration $calendarHydration,
        private readonly OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private readonly RoleGrants $roleGrants,
        private readonly PublicationAccess $publicationAccess,
        private readonly CalendarMemberships $calendarMembershipsForCompact,
        private readonly FreshnessQueries $freshnessQueries,
        private readonly RuleQueries $ruleQueries,
        private readonly PublicationFilterMetadata $publicationFilterMetadata,
        private readonly PublicationCategoryQueries $publicationCategoryQueries,
        private readonly PublicationReadRows $publicationReadRowsForCompact,
        private readonly SelectionQueries $selectionQueries,
        private readonly TextQueries $textQueries,
        private readonly TitleDocumentQueries $titleDocumentQueries,
        private readonly PersonalSourceQueries $personalSourceQueries,
        private readonly ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** Caller supplies an authorized current source.
     * @param iterable<array<string,mixed>> $source Complete currently matching identity stream, never an identity page
     * @param list<mixed> $queryContext Validated criteria and installed query declaration context
     */
    public function read(
        ?AuthenticatedAccount $actor,
        ?AccountAuthority $account,
        iterable $source,
        CatalogueQuery $selection,
        OccurrenceQuery $query,
        array $queryContext,
        ?DateTimeImmutable $now = null,
        ?string $anchorVersion = null,
    ): CatalogueOccurrencePage {
        if ($query->collectionWindow || 'auto' === $query->filters->temporal) {
            throw new InvalidInput('reader.collection_context_required');
        }
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $seen = [];
        $request = (new PageWindowAdmission($this->cursors, $this->readLimits->maxWindowDays))->admit($query, $now);
        $freshness = $this->readFreshness->acquire();
        $timeVersion = $this->installationGuard->checkTemporal();
        $policy = $freshness->view();
        if ('' !== $selection->text || '' !== $query->text) {
            $policy = $policy->forSearch();
        }
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            metadataConnection: $this->connection,
            sourceContext: $policy->pagination->capturesSource(),
            policies: $policy,
        );
        $context->bind($actor, $account);
        $context->append('time-data', [$timeVersion]);
        $context->append('catalogue-sources', $queryContext);
        $context->append('catalogue-anchor', [$anchorVersion]);
        $scope = new PublicationReadScope(account: $account, roleGrants: $this->roleGrants);
        $output = new OccurrenceSet();
        $count = 0;
        $batch = [];
        foreach ($source as $row) {
            ++$count;
            $batch[] = $row;
            if (100 === \count($batch)) {
                $output->add(
                    $this->batch($batch, $account, $scope, $context, $selection, $request, $timeVersion, $seen, $now),
                );
                $batch = [];
            }
        }
        $output->add($this->batch($batch, $account, $scope, $context, $selection, $request, $timeVersion, $seen, $now));
        $snapshot = new CalendarReadSnapshot($output->values(), $context, $this->connection, now: $now);

        return $this->page($snapshot, $query, $request, $count, $queryContext);
    }

    /** @param list<array<string,mixed>> $rows
     * @param array<string,true> $seen deduplicate only within the current read, across its batches
     *
     * @return Generator<int,TemporalOccurrence>
     */
    private function batch(
        array $rows,
        ?AccountAuthority $account,
        PublicationReadScope $scope,
        CalendarReadContext $context,
        CatalogueQuery $selection,
        CalendarPageRequest $request,
        string $timeVersion,
        array &$seen,
        DateTimeImmutable $now,
    ): Generator {
        foreach ($rows as $row) {
            $context->append(
                'catalogue-match',
                [
                    (string) $row['kind'],
                    bin2hex((string) $row['public_uuid']),
                    (string) $row['version'],
                    $row['place_witness'] ?? null,
                ],
            );
        }
        $rows = $this->catalogueQueries->temporalMetadata($rows);
        $collections = array_values(array_filter($rows, static fn(array $row): bool => 'collection' === $row['kind']));
        $members = new CollectionReadMembers(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            calendarMembershipsForCompact: $this->calendarMembershipsForCompact,
        );
        $members->load(array_map(static fn(array $row): string => (string) $row['id'], $collections));
        $members->expand($account, $scope);
        $walker = new CollectionDiscovery(
            connection: $this->connection,
            publicationAccess: $this->publicationAccess,
            compact: true,
            anchored: true,
            preloaded: $members,
        );
        $direct = [];
        foreach ($rows as $row) {
            $context->publication($row, 'content' === $row['kind']);
            if ('collection' === $row['kind']) {
                CalendarPreparationScope::maintenance(
                    parent: (string) $row['id'],
                    freshnessQueries: $this->freshnessQueries,
                );
                foreach ($walker->fromRoot($row, $account, $scope, $context) as $children) {
                    yield from $this->evaluate($children, $context, $selection, $request, $timeVersion, $seen, $now);
                }
            } else {
                $direct[] = $row;
            }
        }
        yield from $this->evaluate($direct, $context, $selection, $request, $timeVersion, $seen, $now);
    }

    /** @param list<array<string,mixed>> $rows
     * @param array<string,true> $seen deduplicate only within the current read, across its batches
     *
     * @return Generator<int,TemporalOccurrence>
     */
    private function evaluate(
        array $rows,
        CalendarReadContext $context,
        CatalogueQuery $selection,
        CalendarPageRequest $request,
        string $timeVersion,
        array &$seen,
        DateTimeImmutable $now,
    ): Generator {
        $owners = [];
        foreach ($rows as $row) {
            $key = 'p' . $row['id'];
            if (($row['requires_anchor'] ?? false) || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $owners[] = $row;
        }
        $evaluator = $this->seriesEvaluator;
        $definitions = new BulkSeriesDefinitions(
            connection: $this->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
        );
        $dateWindow = $selection->dates?->boundaryWindow();
        foreach (
            $definitions->batches(
                $owners,
                $timeVersion,
                $request->window->evaluation,
                absoluteOnly: true,
            ) as $snapshots
        ) {
            foreach ($snapshots as $snapshot) {
                $context->unit($snapshot);
                foreach (
                    $evaluator->evaluate(
                        $snapshot->rule,
                        $snapshot->exceptions,
                        $request->window->evaluation,
                    ) as $slot
                ) {
                    if ($this->matchesCriteria($slot->time, $selection, $dateWindow, $now)) {
                        yield new TemporalOccurrence(
                            SelectionTarget::occurrence(
                                $snapshot->rule->content,
                                $snapshot->rule->series,
                                $slot->originalKey,
                            ), $slot->time,
                        );
                    }
                }
            }
        }
    }

    private function matchesCriteria(
        OccurrenceTime $time,
        CatalogueQuery $selection,
        ?ViewerWindow $dateWindow,
        DateTimeImmutable $now,
    ): bool {
        return (null === $selection->dates
                || $selection->dates->matches(
                    $time,
                    $dateWindow ?? throw new LogicException('reader.date_window_required'),
                ))
            && $selection->matchesTime($time, $now);
    }

    /** @param list<mixed> $queryContext */
    private function page(
        CalendarReadSnapshot $snapshot,
        OccurrenceQuery $query,
        CalendarPageRequest $request,
        int $count,
        array $queryContext,
    ): CatalogueOccurrencePage {
        [$occurrences, $options, $temporal] = (new CalendarPageFilters(
            types: $this->types,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
            locale: $query->locale,
        ))->apply($snapshot, $query->filters, $request->window);
        [$occurrences, $ranks] = (new CalendarRanking(
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            selectionQueries: $this->selectionQueries,
            textQueries: $this->textQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
        ))->apply($snapshot, $occurrences, $query, $request->window);
        $dayCounts = !$query->filters->dayCounts
            ? null
            : (new ViewerDays($request->window))->counts(
                array_map(static fn(TemporalOccurrence $item) => $item->time, $occurrences),
            );
        $scope = [hash('sha256', json_encode($queryContext, JSON_THROW_ON_ERROR))];
        [$publishers, $digest] = $this->pageReadPreparation->prepare(
            $snapshot,
            $query,
            $request->window,
            $request->continuation,
            'catalogue-calendar/1',
            $scope,
        );
        [$selected, $after] = (new CalendarOrdering())->page(
            $occurrences,
            $request->window,
            $request->continuation,
            $request->size,
            $ranks,
        );
        $items = $this->calendarHydration->items(
            $snapshot->context,
            $publishers,
            $selected,
            $query->locale,
            $query->representation,
        );
        if (null !== $temporal) {
            $items = CalendarHydration::states($items, $snapshot->referenceTime(), $query->timezone);
        }
        $next = null === $after ? null : $this->cursors->issue($digest, $after);

        return new CatalogueOccurrencePage(
            $items,
            $next,
            $query->dateFrom,
            $query->dateUntil,
            $query->timezone,
            strtolower($query->locale),
            $count,
            $snapshot->context->policies,
            $options,
            $temporal,
            $query,
            $dayCounts,
        );
    }
}

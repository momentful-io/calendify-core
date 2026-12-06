<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Fixed\FixedCalendarPreparation;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Page\CalendarHydration;
use Calendify\Core\Module\Calendar\Page\CalendarPageFilters;
use Calendify\Core\Module\Calendar\Page\CalendarPageSelection;
use Calendify\Core\Module\Calendar\Page\PageReadPreparation;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\OccurrenceMetadataQueries;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarDiscovery;
use Calendify\Core\Module\Calendar\Source\CalendarPreparationScope;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\BulkSeriesDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Current-authorized historical selection; reuses ordinary discovery, rules, policies and hydration.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CalendarHistory
{
    public function __construct(
        private PageReadPreparation $pageReadPreparation,
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private SignedReadCursor $cursors,
        private TransactionManager $transactionManager,
        private ReadFreshness $readFreshness,
        private InstallationGuard $installationGuard,
        private FixedCalendarPreparation $fixedCalendarPreparation,
        private CalendarDiscovery $calendarDiscovery,
        private CalendarHydration $calendarHydration,
        private PublicationAccess $publicationAccess,
        private RoleGrants $roleGrants,
        private FreshnessQueries $freshnessQueries,
        private OccurrenceMetadataQueries $occurrenceMetadataQueries,
        private RuleQueries $ruleQueries,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublicationReadRows $publicationReadRowsForCompact,
        private PersonalSourceQueries $personalSourceQueries,
        private ?ReadPolicy $policies = null,
    ) {}

    public function read(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceHistoryQuery $query,
    ): CollectionHistoryPage {
        $query = $query->at($this->clock->now());
        $zone = (new LocalTimeResolver())->timezone($query->timezone);
        $cursor = $query->after ?? $query->before;
        $continuation = null === $cursor ? null : $this->cursors->decode($cursor);

        return $this->transactionManager->read(
            function () use ($actor, $collection, $query, $zone, $continuation): CollectionHistoryPage {
                $freshness = $this->readFreshness->acquire($this->policies);
                $admission = CalendarPreparationScope::admit(
                    connection: $this->connection,
                    actor: $actor,
                    root: $collection,
                    freshness: $freshness,
                    publicationAccess: $this->publicationAccess,
                    roleGrants: $this->roleGrants,
                    freshnessQueries: $this->freshnessQueries,
                    occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
                );
                $snapshot = !$query->filters->requiresSelection() ? ($this->fixedCalendarPreparation)->history(
                    $admission,
                    $query,
                    $continuation,
                    $zone,
                ) : null;
                $snapshot ??= $this->canonical($actor, $collection, $query, $zone, $freshness->view());

                return $this->page($snapshot, $collection, $query, $zone, $continuation);
            },
        );
    }

    /** The one-day window captures rule metadata only; it never selects or clips historical occurrences.
     * No historical cache generation or date-window loop is created.
     */
    private function canonical(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceHistoryQuery $query,
        DateTimeZone $zone,
        ReadPolicy $policy,
    ): CalendarReadSnapshot {
        $now = new DateTimeImmutable($query->asOf ?? throw new LogicException('reader.history_cutoff_required'));
        $today = CivilDate::fromString($now->setTimezone($zone)->format('Y-m-d'));
        $capture = ViewerWindow::create($today, $today->plusDays(1), $zone)->evaluation;
        $context = new CalendarReadContext(
            occurrenceMetadataQueries: $this->occurrenceMetadataQueries,
            metadataConnection: $this->connection,
            sourceContext: $policy->pagination->capturesSource(),
            policies: $policy,
        );
        $evaluator = $this->seriesEvaluator;
        $definitions = new BulkSeriesDefinitions(
            connection: $this->connection,
            normalizer: $this->seriesDefinitions,
            ruleQueries: $this->ruleQueries,
            installationGuard: $this->installationGuard,
            publicationAccess: $this->publicationAccess,
        );
        $timeVersion = $this->installationGuard->checkTemporal();
        $seen = $output = [];
        foreach (($this->calendarDiscovery)->batches($actor, $collection, $context) as $rows) {
            $owners = [];
            foreach ($rows as $row) {
                if (!isset($seen['p' . $row['id']])) {
                    $seen['p' . $row['id']] = true;
                    $owners[] = $row;
                }
            }
            foreach ($definitions->batches($owners, $timeVersion, $capture) as $snapshots) {
                foreach ($snapshots as $snapshot) {
                    $context->unit($snapshot);
                    foreach ($evaluator->fixedHistory($snapshot->rule, $snapshot->exceptions) as $slot) {
                        if ('past' === $slot->time->stateAt($now, $zone->getName())) {
                            $output[] = new TemporalOccurrence(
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
        $context->append('time-data', [$timeVersion]);

        return new CalendarReadSnapshot($output, $context, $this->connection, now: $now);
    }

    private function page(
        CalendarReadSnapshot $snapshot,
        Identity $collection,
        OccurrenceHistoryQuery $query,
        DateTimeZone $zone,
        ?OccurrenceContinuation $continuation,
    ): CollectionHistoryPage {
        [$items, $options] = (new CalendarPageFilters(
            types: $this->types,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
            locale: $query->locale,
        ))->history($snapshot, $query->filters);
        [$publishers, $digest] = $this->pageReadPreparation->history($snapshot, $query, $continuation, $collection);
        [$selected, $more] = $snapshot->selectedPage ?? $this->select($items, $query, $zone, $continuation);
        [$header, $page] = $this->calendarHydration->load(
            $snapshot->context,
            $publishers,
            $collection,
            $selected,
            $query->locale,
            representation: $query->representation,
        );
        $page = CalendarHydration::states($page, $snapshot->now, $zone->getName());
        $older = null !== $query->before || null !== $more;
        $newer = null !== $query->after || (null !== $query->before && null !== $more);
        $order = new ViewerOrder($zone);
        $next = $older && [] !== $selected ? $this->cursors->issue(
            $digest,
            OccurrenceOrderKey::create(
                $selected[array_key_last($selected)]->time,
                $selected[array_key_last($selected)]->target,
                $order,
            ),
        ) : null;
        $previous = $newer && [] !== $selected ? $this->cursors->issue(
            $digest,
            OccurrenceOrderKey::create($selected[0]->time, $selected[0]->target, $order),
        ) : null;

        return new CollectionHistoryPage(
            $header,
            $page,
            $next,
            $previous,
            $query,
            $snapshot->context->policies,
            $options,
        );
    }

    /** @param list<TemporalOccurrence> $items
     * @return array{list<TemporalOccurrence>,?OccurrenceOrderKey}
     */
    private function select(
        array $items,
        OccurrenceHistoryQuery $query,
        DateTimeZone $zone,
        ?OccurrenceContinuation $continuation,
    ): array {
        $selection = new CalendarPageSelection($query->pageSize, null === $query->before);
        $order = new ViewerOrder($zone);
        $seen = [];
        foreach ($items as $item) {
            $key = OccurrenceOrderKey::create($item->time, $item->target, $order);
            $identity = bin2hex($item->target->digest());
            if (isset($seen[$identity])) {
                throw new OperationFailed('evaluation.duplicate_original_key');
            }
            $seen[$identity] = true;
            if (null === $continuation
                || (null === $query->before
                    ? $key->compare($continuation->after) < 0
                    : $key->compare(
                        $continuation->after,
                    ) > 0)) {
                $selection->offer([[$key, $item]]);
            }
        }
        [$page, $more] = $selection->finish();

        return [null === $query->before ? $page : array_reverse($page), $more];
    }
}

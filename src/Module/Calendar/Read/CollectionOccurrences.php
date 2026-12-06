<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\CollectionOccurrencesInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceHistoryQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerDays;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Page\CalendarHydration;
use Calendify\Core\Module\Calendar\Page\CalendarOrdering;
use Calendify\Core\Module\Calendar\Page\CalendarPageFilters;
use Calendify\Core\Module\Calendar\Page\CalendarRanking;
use Calendify\Core\Module\Calendar\Page\PageReadPreparation;
use Calendify\Core\Module\Calendar\Page\PageWindowAdmission;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Security\SignedReadCursor;
use LogicException;

/** Select and project a complete canonical calendar page within an operation-local source read.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CollectionOccurrences implements CollectionOccurrencesInterface
{
    private const string CURSOR_CONTEXT = 'calendar-page/2';

    public function __construct(
        private PageReadPreparation $pageReadPreparation,
        private CalendarReadSource $temporal,
        private TypeRegistry $types,
        private SignedReadCursor $cursors,
        private OperationAvailability $operationAvailability,
        private ReadPolicy $readPolicy,
        private CalendarHydration $calendarHydration,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private SelectionQueries $selectionQueries,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
        private TextQueries $textQueries,
        private TitleDocumentQueries $titleDocumentQueries,
        private RoleGrants $roleGrants,
        private PersonalSourceQueries $personalSourceQueries,
        private ReadLimits $readLimits = new ReadLimits(),
        private ?CalendarHistory $archive = null,
    ) {}

    public function history(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceHistoryQuery $query,
    ): CollectionHistoryPage {
        return ($this->archive ?? throw new LogicException('reader.history_not_composed'))->read(
            $actor,
            $collection,
            $query,
        );
    }

    /** Return a complete authorized page for adapter serialization and delivery. */
    public function read(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceQuery $query,
    ): CollectionOccurrencePage {
        if (!$query->collectionWindow) {
            // Reject an invalid caller window/cursor before any SQL admission.
            (new PageWindowAdmission($this->cursors, $this->readLimits->maxWindowDays))->admit($query);
        }

        return $this->temporal->display(
            $actor,
            function () use ($actor, $collection, $query): CollectionOccurrencePage {
                [$query, $now, $admission] = $this->temporal->prepareQuery($actor, $collection, $query);
                $request = (new PageWindowAdmission($this->cursors, $this->readLimits->maxWindowDays))->admit(
                    $query,
                    $now,
                );

                return $this->temporal->consume(
                    $actor,
                    $collection,
                    $request->window->evaluation,
                    fn(CalendarReadSnapshot $snapshot): CollectionOccurrencePage => $this->page(
                        $snapshot,
                        $collection,
                        $query,
                        $request->window,
                        $request->continuation,
                    ),
                    page: $request,
                    admission: $admission,
                );
            },
        );
    }

    private function page(
        CalendarReadSnapshot $snapshot,
        Identity $collection,
        OccurrenceQuery $query,
        ViewerWindow $window,
        ?OccurrenceContinuation $continuation,
    ): CollectionOccurrencePage {
        [$occurrences, $filterOptions, $temporal] = (new CalendarPageFilters(
            types: $this->types,
            publicationFilterMetadata: $this->publicationFilterMetadata,
            publicationCategoryQueries: $this->publicationCategoryQueries,
            publicationAccess: $this->publicationAccess,
            publicationReadRowsForCompact: $this->publicationReadRowsForCompact,
            personalSourceQueries: $this->personalSourceQueries,
            roleGrants: $this->roleGrants,
            locale: $query->locale,
        ))->apply($snapshot, $query->filters, $window);
        [$occurrences, $ranks] = (new CalendarRanking(
            operationAvailability: $this->operationAvailability,
            readPolicy: $this->readPolicy,
            selectionQueries: $this->selectionQueries,
            textQueries: $this->textQueries,
            titleDocumentQueries: $this->titleDocumentQueries,
        ))->apply($snapshot, $occurrences, $query, $window);
        $dayCounts = !$query->filters->dayCounts
            ? null
            : (new ViewerDays($window))->counts(
                array_map(static fn(TemporalOccurrence $item) => $item->time, $occurrences),
            );
        [$publishers, $digest] = $this->pageReadPreparation->prepare(
            $snapshot,
            $query,
            $window,
            $continuation,
            self::CURSOR_CONTEXT,
            [(string) $collection],
        );
        [$page, $after] = $snapshot->selectedPage ?? (new CalendarOrdering())->page(
            $occurrences,
            $window,
            $continuation,
            $query->pageSize,
            $ranks,
        );
        [$header, $items] = $this->calendarHydration->load(
            $snapshot->context,
            $publishers,
            $collection,
            $page,
            $query->locale,
            representation: $query->representation,
        );
        if (null !== $temporal) {
            $items = CalendarHydration::states($items, $snapshot->referenceTime(), $window->zone->getName());
        }
        $next = null === $after ? null : $this->cursors->issue($digest, $after);

        return new CollectionOccurrencePage(
            $header,
            $items,
            $next,
            $query->dateFrom,
            $query->dateUntil,
            $window->zone->getName(),
            strtolower($query->locale),
            $snapshot->context->policies,
            $filterOptions,
            $temporal,
            $query,
            $dayCounts,
        );
    }
}

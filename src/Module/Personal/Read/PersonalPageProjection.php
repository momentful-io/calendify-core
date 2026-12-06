<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerDays;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Calendar\Page\CalendarHydration;
use Calendify\Core\Module\Calendar\Page\CalendarOrdering;
use Calendify\Core\Module\Calendar\Page\CalendarPageFilters;
use Calendify\Core\Module\Calendar\Page\CalendarPageRequest;
use Calendify\Core\Module\Calendar\Page\CalendarRanking;
use Calendify\Core\Module\Calendar\Page\PageReadPreparation;
use Calendify\Core\Module\Calendar\Persistence\PublicationFilterMetadata;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Persistence\PersonalSourceQueries;
use Calendify\Core\Module\Personal\Persistence\SelectionQueries;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\Persistence\TitleDocumentQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\SignedReadCursor;
use Calendify\Core\Shared\Text\PublicationTexts;

/** Project a complete current owner snapshot using shared ordering, display and bounded hydration.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PersonalPageProjection
{
    public function __construct(
        private PageReadPreparation $pageReadPreparation,
        private TypeRegistry $types,
        private SignedReadCursor $cursors,
        private OperationAvailability $operationAvailability,
        private ReadPolicy $readPolicy,
        private CalendarHydration $calendarHydration,
        private PublicationQueries $publicationQueries,
        private PublicationFilterMetadata $publicationFilterMetadata,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublicationAccess $publicationAccess,
        private PublicationReadRows $publicationReadRowsForCompact,
        private SelectionQueries $selectionQueries,
        private TextQueries $textQueries,
        private TitleDocumentQueries $titleDocumentQueries,
        private RoleGrants $roleGrants,
        private PersonalSourceQueries $personalSourceQueries,
    ) {}

    /** @param list<PersonalRunSource> $runs Current owned and independently admitted sources */
    public function page(
        CalendarReadSnapshot $snapshot,
        OccurrenceQuery $query,
        CalendarPageRequest $request,
        array $runs = [],
    ): PersonalStreamPage {
        $window = $request->window;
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
            $request->continuation,
            'personal-stream/2',
            [],
        );
        [$page, $after] = $snapshot->selectedPage ?? (new CalendarOrdering())->page(
            $occurrences,
            $window,
            $request->continuation,
            $request->size,
            $ranks,
        );
        $items = $this->calendarHydration->items(
            $snapshot->context,
            $publishers,
            $page,
            $query->locale,
            representation: $query->representation,
        );
        if (null !== $temporal) {
            $items = CalendarHydration::states($items, $snapshot->referenceTime(), $window->zone->getName());
        }
        $next = null === $after ? null : $this->cursors->issue($digest, $after);

        return new PersonalStreamPage(
            $items,
            $next,
            $query->dateFrom,
            $query->dateUntil,
            $window->zone->getName(),
            strtolower($query->locale),
            $snapshot->context->policies,
            $snapshot->context->streamProfile,
            $filterOptions,
            $temporal,
            $query,
            $this->runViews($items, $runs, $snapshot, $query->locale),
            $dayCounts,
        );
    }

    /** @param list<OccurrenceItem> $items Selected page only
     * @param list<PersonalRunSource> $runs Already owned/current-admitted run roots
     *
     * @return array<string,ProgrammeRun>
     */
    private function runViews(array $items, array $runs, CalendarReadSnapshot $snapshot, string $locale): array
    {
        $wanted = [];
        foreach ($items as $item) {
            if (null !== $item->target->run) {
                $wanted[(string) $item->target->run] = true;
            }
        }
        $selected = array_values(
            array_filter($runs, static fn(PersonalRunSource $run): bool => isset($wanted[(string) $run->id])),
        );
        $roots = [];
        $languages = [];
        $texts = new PublicationTexts();
        foreach ($selected as $run) {
            $row = $snapshot->context->metadata($run->collection);
            $roots[$run->collectionKey] = $row;
            $languages = [...$languages, ...$texts->chain($locale, (string) $row['default_locale'])];
        }
        $titles = [];
        foreach (
            ($this->publicationQueries)->linkTitles(
                array_map('strval', array_keys($roots)),
                array_values(array_unique($languages)),
            ) as $row
        ) {
            $titles[(string) $row['publication_id']][strtolower(
                (string) $row['locale'],
            )] = ['title' => (string) $row['title']];
        }
        $result = [];
        foreach ($selected as $run) {
            [$fields, $effective] = $texts->select(
                $titles[$run->collectionKey] ?? [],
                $locale,
                (string) $roots[$run->collectionKey]['default_locale'],
            );
            $result[(string) $run->id] = new ProgrammeRun(
                $run->id,
                (string) $run->anchor,
                $run->timezone,
                'active',
                $run->collection,
                $fields['title'],
                $effective['title'] ?? null,
            );
        }

        return $result;
    }
}

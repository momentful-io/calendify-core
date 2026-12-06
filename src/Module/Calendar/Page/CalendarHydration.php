<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\Publisher as PublisherView;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection as CalendarPublication;
use Calendify\Core\Api\Publishing\Value\Read\PublicationReadShape;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Media\MediaPresentation;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Module\Media\Persistence\MediaUseQueries;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\Persistence\LocationQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\PublicationLocations;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Text\PublicationTexts;
use DateTimeImmutable;
use LogicException;

/** Map the selected page in batches without per-item application reads or complete type payloads.
 * @phpstan-type PageDetails array{locations:array<string,Location>,categories:array<string,list<Category>>,covers:array<string,MediaView>,subscribers:array<string,int>,eventPlaces:array<string,array{locationType:string,virtualLocationName:?string,virtualLocationUrl:?string}>}
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CalendarHydration
{
    public function __construct(
        private TypeRegistry $types,
        private CalendarTexts $calendarTexts,
        private PublicationLocations $publicationLocations,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private LocationQueries $locationQueries,
        private ProgrammeRunQueries $programmeRunQueries,
        private MediaQueries $mediaQueries,
        private MediaUseQueries $mediaUseQueries,
    ) {}

    /** Page-only current presentation state; temporal selection already happened before paging.
     * @param list<OccurrenceItem> $items
     *
     * @return list<OccurrenceItem>
     */
    public static function states(array $items, DateTimeImmutable $now, string $timezone): array
    {
        return array_map(static function (OccurrenceItem $item) use ($now, $timezone): OccurrenceItem {
            return new OccurrenceItem(
                $item->target,
                $item->time,
                $item->publication,
                $item->time->stateAt($now, $timezone),
            );
        }, $items);
    }

    /**
     * @param list<TemporalOccurrence> $page
     *
     * @return array{CalendarPublication, list<OccurrenceItem>}
     */
    public function load(
        CalendarReadContext $context,
        CalendarPublishers $publisherPolicy,
        Identity $root,
        array $page,
        string $locale,
        PublicationReadShape $representation = PublicationReadShape::Full,
    ): array {
        [$header, $items] = $this->hydrate($context, $publisherPolicy, $root, $page, $locale, $representation);
        if (null === $header) {
            throw new LogicException('reader.missing_root_header');
        }

        return [$header, $items];
    }

    /**
     * @param list<TemporalOccurrence> $page
     *
     * @return array{?CalendarPublication, list<OccurrenceItem>}
     */
    private function hydrate(
        CalendarReadContext $context,
        CalendarPublishers $publisherPolicy,
        ?Identity $root,
        array $page,
        string $locale,
        PublicationReadShape $representation,
    ): array {
        [$rootRow, $owners] = $this->owners($context, $root, $page);
        if ([] === $owners) {
            return [null, []];
        }
        $loader = $this->calendarTexts;
        $texts = $this->texts(
            array_values($owners),
            $locale,
            $representation,
            null === $rootRow ? null : (string) $rootRow['id'],
        );
        $overrides = $loader->overrides(
            $page,
            array_values($owners),
            $this->bodyAvailable($representation) || ($context->policies?->checks->source() ?? true),
        );
        [$publishers, $details, $streams] = $this->displayContext(
            array_values($owners),
            $publisherPolicy,
            $context,
            $locale,
        );
        if (null !== $rootRow && !isset($texts['p' . $rootRow['id']])) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $calendar = null === $rootRow
            ? null
            : $this->publication(
                $rootRow,
                $texts,
                [],
                $publishers,
                $locale,
                $details,
                bodyAvailable: $this->bodyAvailable($representation, true),
            );
        $items = [];
        foreach ($page as $occurrence) {
            $row = $context->metadata($occurrence->target->publication);
            if (!isset($texts['p' . $row['id']])) {
                continue;
            }
            $display = $this->publication(
                $row,
                $texts,
                $overrides[bin2hex($occurrence->target->digest())] ?? [],
                $publishers,
                $locale,
                $details,
                $streams[(string) $row['id']] ?? null,
                bodyAvailable: $this->bodyAvailable($representation),
            );
            $items[] = new OccurrenceItem($occurrence->target, $occurrence->time, $display);
        }

        return [$calendar, $items];
    }

    /** @param list<TemporalOccurrence> $page
     * @return array{array<string,mixed>|null,array<string,array<string,mixed>>}
     */
    private function owners(CalendarReadContext $context, ?Identity $root, array $page): array
    {
        $wanted = array_map(static fn(TemporalOccurrence $item): Identity => $item->target->publication, $page);
        if (null !== $root) {
            $wanted[] = $root;
        }
        $context->prepareMetadata($wanted);
        $rootRow = null === $root ? null : $context->metadata($root);
        $owners = null === $rootRow ? [] : ['p' . $rootRow['id'] => $rootRow];
        foreach ($page as $occurrence) {
            $row = $context->metadata($occurrence->target->publication);
            $owners['p' . $row['id']] = $row;
        }

        return [$rootRow, $owners];
    }

    /** @param list<array<string,mixed>> $owners
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function texts(
        array $owners,
        string $locale,
        PublicationReadShape $representation,
        ?string $headerKey,
    ): array {
        $full = $summary = [];
        foreach ($owners as $row) {
            if ($this->bodyAvailable($representation, (string) $row['id'] === $headerKey)) {
                $full[] = $row;
            } else {
                $summary[] = $row;
            }
        }
        $loader = $this->calendarTexts;

        return ([] === $full ? [] : $loader->load($full, $locale)) + ([] === $summary
                ? []
                : $loader->load(
                    $summary,
                    $locale,
                    false,
                ));
    }

    private function bodyAvailable(PublicationReadShape $representation, bool $header = false): bool
    {
        return PublicationReadShape::Full === $representation
            || ($header
                && PublicationReadShape::Page === $representation);
    }

    /** Resolve only the relations used by this representation, after common item admission.
     * @param list<array<string,mixed>> $owners
     *
     * @return array{array<string,PublisherView>,PageDetails,array<string,string|null>}
     */
    private function displayContext(
        array $owners,
        CalendarPublishers $publisherPolicy,
        CalendarReadContext $context,
        string $locale,
    ): array {
        $details = $this->details($owners, $locale);

        return [
            $publisherPolicy->views($owners),
            $details,
            $this->publicationLocations->liveStreams(
                array_values(
                    array_filter(
                        $owners,
                        static fn(array $row): bool => isset($details['locations'][(string) $row['id']]),
                    ),
                ),
                $context->authority(),
            ),
        ];
    }

    /** @param list<array<string,mixed>> $owners Admitted page rows only; no traversal or raw originals
     * @return PageDetails
     */
    private function details(array $owners, string $locale): array
    {
        $categories = $locations = $eventPlaces = [];
        foreach (array_chunk($owners, 100) as $chunk) {
            $categories += $this->publicationCategoryQueries->forPublications($chunk);
            $contents = array_values(array_filter($chunk, static fn(array $row): bool => 'content' === $row['kind']));
            $locations += $this->locationQueries->forContents($contents);
            if ($this->types->supportsPayloadSchema(EventType::KEY, 'urn:calendify:payload:content-event:1')) {
                $eventPlaces += $this->locationQueries->eventPlaces(
                    array_values(
                        array_filter($chunk, static fn(array $row): bool => EventType::KEY === $row['type_key']),
                    ),
                );
            }
        }
        $collections = array_map(static fn(array $row): string => (string) $row['id'],
            array_values(array_filter($owners, static fn(array $row): bool => 'collection' === $row['kind'])));

        return [
            'categories' => $categories,
            'locations' => $locations,
            'covers' => MediaPresentation::covers(
                owners: $owners,
                locale: $locale,
                mediaQueries: $this->mediaQueries,
                mediaUseQueries: $this->mediaUseQueries,
            ),
            'subscribers' => $this->programmeRunQueries->subscriberCounts($collections),
            'eventPlaces' => $eventPlaces,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, array<string, mixed>>> $texts
     * @param array<string, array<string, string|null>|null> $overrides
     * @param array<string, PublisherView> $publishers
     * @param PageDetails $details
     */
    private function publication(
        array $row,
        array $texts,
        array $overrides,
        array $publishers,
        string $locale,
        array $details,
        ?string $liveStreamUrl = null,
        bool $bodyAvailable = true,
    ): CalendarPublication {
        $id = (string) $row['id'];
        $location = $details['locations'][$id] ?? null;
        $cover = $details['covers'][$id] ?? null;
        $categories = $details['categories'][$id] ?? [];
        [$fields, $languages] = (new PublicationTexts())->select(
            $texts['p' . $row['id']] ?? [],
            $locale,
            (string) $row['default_locale'],
            $overrides,
        );
        if (!$bodyAvailable) {
            $fields['body'] = null;
            unset($languages['body']);
        }

        return new CalendarPublication(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['type_key'],
            (string) $row['version'],
            null !== $this->types->find((string) $row['type_key']),
            $fields['title'] ?? '',
            $fields['summary'],
            $fields['body'],
            $languages,
            null === $row['event_status'] ? null : (string) $row['event_status'],
            null === $row['spoken_locale'] ? null : (string) $row['spoken_locale'],
            $publishers['p' . $row['publisher_id']] ?? null,
            $location,
            $liveStreamUrl,
            $cover,
            $categories,
            (string) $row['visibility'],
            'collection' === $row['kind'] ? ($details['subscribers']['p' . $id] ?? 0) : null,
            ...
            ($details['eventPlaces'][$id] ?? []),
            bodyAvailable: $bodyAvailable,
        );
    }

    /**
     * @param list<TemporalOccurrence> $page
     *
     * @return list<OccurrenceItem>
     */
    public function items(
        CalendarReadContext $context,
        CalendarPublishers $publisherPolicy,
        array $page,
        string $locale,
        PublicationReadShape $representation = PublicationReadShape::Full,
    ): array {
        return $this->hydrate($context, $publisherPolicy, null, $page, $locale, $representation)[1];
    }

    /** Shared display hydration for an authorized undated outline; no synthetic occurrence required.
     * @param list<array<string,mixed>> $owners At most 101 distinct admitted page/root rows
     *
     * @return array<string,CalendarPublication> Internal publication keys
     */
    public function summaries(
        array $owners,
        CalendarPublishers $publisherPolicy,
        string $locale,
        PublicationReadShape $representation = PublicationReadShape::Full,
        ?string $headerKey = null,
    ): array {
        $texts = $this->texts($owners, $locale, $representation, $headerKey);
        $publishers = $publisherPolicy->views($owners);
        $details = $this->details($owners, $locale);
        $views = [];
        foreach ($owners as $row) {
            $views['p' . $row['id']] = $this->publication(
                $row,
                $texts,
                [],
                $publishers,
                $locale,
                $details,
                bodyAvailable: $this->bodyAvailable($representation, (string) $row['id'] === $headerKey),
            );
        }

        return $views;
    }
}

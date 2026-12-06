<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\CatalogueItem;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Dto\PublicationLink;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Calendar\Page\CalendarPublishers;
use Calendify\Core\Module\Media\MediaPresentation;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Module\Media\Persistence\MediaUseQueries;
use Calendify\Core\Module\Personal\Persistence\ProgrammeRunQueries;
use Calendify\Core\Module\Publishing\Persistence\LocationQueries;
use Calendify\Core\Module\Publishing\Persistence\MainCollectionQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationCategoryQueries;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\TextQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\PublicationContextReader;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Text\PublicationTexts;

/** Batch display projections for admitted catalogue and related-entry pages. Authorization and time evaluation remain with the caller.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class CataloguePresentation
{
    public function __construct(
        private TypeRegistry $types,
        private ProgrammeRunQueries $programmeRunQueries,
        private TextQueries $textQueries,
        private PublicationCategoryQueries $publicationCategoryQueries,
        private PublisherQueries $publisherQueries,
        private MainCollectionQueries $mainCollectionQueries,
        private PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
        private LocationQueries $locationQueries,
        private RoleGrants $roleGrants,
        private PublisherAccess $publisherAccess,
        private MediaQueries $mediaQueries,
        private MediaUseQueries $mediaUseQueries,
        private bool $mainConsistency = true,
    ) {}

    /** @param list<array<string,mixed>> $rows
     * @return list<CatalogueItem>
     *                             Hydrate bounded display batches while preserving the publisher and publication keyspace guard
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    public function hydrate(array $rows, string $locale, ?AccountAuthority $account): array
    {
        $publications = array_values(array_filter($rows, static fn(array $row): bool => 'publisher' !== $row['kind']));
        $publisherDisplay = new CalendarPublishers(
            roleGrants: $this->roleGrants,
            publisherAccess: $this->publisherAccess,
            publisherQueries: $this->publisherQueries,
        );
        $publisherDisplay->preparePage($publications, $account);
        $publisherViews = $publisherDisplay->views($publications);
        $covers = MediaPresentation::covers(
            owners: $publications,
            locale: $locale,
            mediaQueries: $this->mediaQueries,
            mediaUseQueries: $this->mediaUseQueries,
        );
        $collections = array_values(
            array_filter(
                $publications,
                static fn(array $row): bool => 'collection' === $row['kind'] && !isset($row['popularity']),
            ),
        );
        $counts = $this->programmeRunQueries->subscriberCounts(
            array_map(static fn(array $row): string => (string) $row['id'], $collections),
        );
        $texts = [] === $publications ? [] : $this->textQueries->summaries($publications, $locale);
        $categories = $this->publicationCategoryQueries->forPublications($publications);
        [$locations, $eventPlaces] = $this->places($publications);
        $mainCollections = $this->mainCollections($publications, $account, $locale);
        $publishers = [];
        foreach ($rows as $row) {
            if ('publisher' === $row['kind']) {
                $publishers['p' . $row['id']] = $row;
            }
        }
        $names = [];
        foreach ([] === $publishers ? [] : $this->publisherQueries->publisherNames($publishers) as $row) {
            $names['p' . $row['id']] = (string) $row['name'];
        }
        $items = [];
        foreach ($rows as $row) {
            $row['publisher_display'] = $publisherViews['p' . ($row['publisher_id'] ?? '')] ?? null;
            $row['subscriber_count'] = 'collection' === $row['kind'] ? $row['popularity'] ?? $counts['p' . $row['id']]
                ?? 0 : null;
            $row['cover_display'] = 'publisher' === $row['kind'] ? null : $covers[(string) $row['id']] ?? null;
            $row['event_place'] = $eventPlaces[(string) $row['id']] ?? [];
            $row['main_display'] = $mainCollections[(string) $row['id']] ?? null;
            $items[] = $this->item($row, $texts, $names, $categories, $locations, $locale);
        }

        return array_values(array_filter($items));
    }

    /** Bounded place projections for admitted page entries, not complete type payloads.
     * @param list<array<string,mixed>> $publications
     *
     * @return array{array<string,Location>,array<string,array{locationType:string,virtualLocationName:?string,virtualLocationUrl:?string}>}
     */
    private function places(array $publications): array
    {
        $locations = $this->locationQueries->forContents(
            array_values(array_filter($publications, static fn(array $row): bool => 'content' === $row['kind'])),
        );
        $eventPlaces = $this->types->supportsPayloadSchema(EventType::KEY, 'urn:calendify:payload:content-event:1')
            ? $this->locationQueries->eventPlaces(
                array_values(
                    array_filter($publications, static fn(array $row): bool => EventType::KEY === $row['type_key']),
                ),
            ) : [];

        return [$locations, $eventPlaces];
    }

    /** Page-only relationship projection: independent parent admission before batched text hydration.
     * @param list<array<string,mixed>> $publications
     *
     * @return array<string,PublicationLink>
     */
    private function mainCollections(array $publications, ?AccountAuthority $account, string $locale): array
    {
        $assignments = $this->mainCollectionQueries->assigned(array_column($publications, 'id'));
        $rows = $this->publicationQueries->readMetadata(
            array_values(array_unique($assignments)),
            $this->mainConsistency,
            null !== $account,
        );
        $rows = $this->publicationAccess->readableBatch($rows, $account);
        $links = PublicationContextReader::links(
            rows: $rows,
            locale: $locale,
            publicationQueries: $this->publicationQueries,
        );
        $byUuid = array_combine(array_column($rows, 'public_uuid'), $links);
        $result = [];
        foreach ($assignments as $child => $parent) {
            if (isset($byUuid[$parent])) {
                $result[$child] = $byUuid[$parent];
            }
        }

        return $result;
    }

    /** One admitted page row; publisher and publication keys belong to separate identity tables.
     * @param array<string,mixed> $row
     * @param array<string,array<string,array<string,mixed>>> $texts
     * @param array<string,string> $names
     * @param array<string,list<Category>> $categories
     * @param array<string,Location> $locations
     */
    private function item(
        array $row,
        array $texts,
        array $names,
        array $categories,
        array $locations,
        string $locale,
    ): ?CatalogueItem {
        if ('publisher' === $row['kind'] ? !isset($names['p' . $row['id']]) : !isset($texts['p' . $row['id']])) {
            return null;
        }
        $publisher = 'publisher' === $row['kind'];
        [$fields, $languages] = $publisher ? [['title' => $names['p' . $row['id']], 'summary' => null], []]
            : (new PublicationTexts())->select($texts['p' . $row['id']], $locale, (string) $row['default_locale']);

        return new CatalogueItem(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['kind'],
            $publisher ? null : (string) $row['type_key'],
            $fields['title'] ?? '',
            $fields['summary'],
            $languages['title'] ?? null,
            (string) $row['version'],
            $publisher ? [] : $categories[(string) $row['id']] ?? [],
            $publisher ? null : $locations[(string) $row['id']] ?? null,
            $row['date_time'] ?? null,
            $row['publisher_display'],
            $row['subscriber_count'],
            $row['cover_display'],
            ...
            $row['event_place'],
            mainCollection: $row['main_display'],
            visibility: $publisher ? null : (string) $row['visibility'],
        );
    }
}

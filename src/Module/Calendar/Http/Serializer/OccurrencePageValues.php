<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\Serializer;

use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\PersonalUse\Dto\ProgrammeRun;
use Calendify\Core\Api\Publishing\Dto\CatalogueOccurrencePage;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection;
use Calendify\Core\Api\Temporal\Dto\CollectionHistoryPage;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;

/** Same authorized field set for the actual JSON/XML delivery encoders; no query or policy. */
final class OccurrencePageValues
{
    /** @return array<string, mixed> */
    public function metadata(
        CollectionOccurrencePage|CollectionHistoryPage|PersonalStreamPage|CatalogueOccurrencePage $page,
    ): array {
        if ($page instanceof CollectionHistoryPage) {
            return $this->historyMetadata($page);
        }
        $metadata = $page instanceof CollectionOccurrencePage ? [
            'calendar' => $this->publication(
                $page->collection,
                $page->locale,
            ),
        ] : [];
        if ($page instanceof CatalogueOccurrencePage) {
            $metadata['matchedIdentities'] = $page->matchedIdentities;
        }
        $metadata['window'] = [
            'dateFrom' => $page->dateFrom,
            'dateUntil' => $page->dateUntil,
            'timezone' => $page->timezone,
            'locale' => $page->locale,
        ];
        $metadata += array_filter([
            'dayCounts' => $page->dayCounts,
            'filterOptions' => [] === $page->filterOptions ? null : $page->filterOptions,
            'temporalFilter' => $page->temporalFilter,
        ], static fn(mixed $value): bool => null !== $value);
        if ($page instanceof PersonalStreamPage && [] !== $page->programmeRuns) {
            $metadata['programmeRuns'] = array_values(array_map(static fn(ProgrammeRun $run): array
                => [
                    'id' => (string) $run->id,
                    'anchorDate' => $run->anchorDate,
                    'timezone' => $run->timezone,
                    'state' => $run->state,
                    'programme' => null === $run->programme ? null : (string) $run->programme,
                    'title' => $run->title,
                    'titleLocale' => $run->titleLocale,
                ], $page->programmeRuns));
        }

        return $metadata;
    }

    /** @return array<string,mixed> */
    private function historyMetadata(CollectionHistoryPage $page): array
    {
        return [
            'calendar' => $this->publication($page->collection, $page->locale),
            'history' => [
                'asOf' => $page->query->asOf,
                'timezone' => $page->timezone,
                'locale' => $page->locale,
                'order' => 'start_desc',
            ],
            'previousCursor' => $page->previousCursor,
            'temporalFilter' => 'past',
        ] + ([] === $page->filterOptions ? [] : ['filterOptions' => $page->filterOptions]);
    }

    /** @return array<string, mixed> */
    public function publication(PublicationProjection $publication, string $locale = 'en'): array
    {
        $publisher = $publication->publisher;

        $values = [
            'id' => (string) $publication->id,
            'type' => $publication->type,
            'version' => $publication->version,
            'typeAvailable' => $publication->typeAvailable,
            'title' => $publication->title,
            'summary' => $publication->summary,
            'body' => $publication->body,
            'textLocales' => (object) $publication->textLocales,
            'eventStatus' => $publication->eventStatus,
            'spokenLocale' => $publication->spokenLocale,
            'publisher' => null === $publisher
                ? null
                : [
                    'id' => (string) $publisher->id,
                    'name' => $publisher->name,
                    'visibility' => $publisher->visibility,
                    'version' => $publisher->version,
                ],
            'capabilities' => ['media' => $publication->mediaAvailable, 'facets' => $publication->facetsAvailable],
        ];
        if (!$publication->bodyAvailable) {
            unset($values['body']);
        }
        $values['cover'] = null === $publication->cover ? null : self::media($publication->cover);
        $values['categories'] = array_map(
            static fn(Category $category): array => [
                'id' => (string) $category->id,
                'label' => $category->details->labelFor($locale),
            ],
            $publication->categories,
        );
        $values['visibility'] = $publication->visibility;
        $values['subscriberCount'] = $publication->subscriberCount;
        if (null !== $publication->locationType) {
            $values += [
                'locationType' => $publication->locationType,
                'virtualLocationName' => $publication->virtualLocationName,
                'virtualLocationUrl' => $publication->virtualLocationUrl,
            ];
        }
        if (null !== $publication->location) {
            $place = $publication->location->details;
            $values['location'] = [
                'id' => (string) $publication->location->id,
                'label' => $place->label,
                'street' => $place->street,
                'postalCode' => $place->postalCode,
                'city' => $place->city,
                'region' => $place->region,
                'country' => $place->country?->value,
            ];
        }
        if (null !== $publication->liveStreamUrl) {
            $values['liveStreamUrl'] = $publication->liveStreamUrl;
        }

        return $values;
    }

    /** Same safe contextual fields for JSON/XML/list projections; no original/owner/provenance payload.
     * @return array<string,mixed>
     */
    public static function media(MediaView $view): array
    {
        return [
            'id' => (string) $view->id,
            'slot' => $view->slot,
            'locale' => $view->locale,
            'alt' => $view->alt,
            'caption' => $view->caption,
            'credit' => $view->credit,
            'license' => $view->license,
            'rightsHolder' => $view->rightsHolder,
            'width' => $view->width,
            'height' => $view->height,
            'requiredAttribution' => null === $view->requiredAttribution
                ? null
                : [
                    'creator' => $view->requiredAttribution->creator,
                    'sourceUrl' => $view->requiredAttribution->sourceUrl,
                    'originalLicenseCode' => $view->requiredAttribution->originalLicenseCode,
                ],
        ];
    }

    /** @return array<string, mixed> */
    public function item(OccurrenceItem $item, string $locale = 'en'): array
    {
        $target = $item->target;

        $values = [
            'target' => [
                'publicationId' => (string) $target->publication,
                'seriesId' => null === $target->series ? null : (string) $target->series,
                'originalKey' => $target->originalKey,
                'runId' => null === $target->run ? null : (string) $target->run,
                'placementPath' => null === $target->path ? null : (string) $target->path,
            ],
            'time' => $item->time->columns(),
            'publication' => $this->publication($item->publication, $locale),
        ];
        if (null !== $item->temporalState) {
            $values['temporalState'] = $item->temporalState;
        }

        return $values;
    }
}

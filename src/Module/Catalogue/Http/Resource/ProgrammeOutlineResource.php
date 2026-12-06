<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutline;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineItem;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection;
use Calendify\Core\Api\Temporal\Dto\OccurrenceFilters;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Calendar\Http\Serializer\OccurrencePageValues;
use Calendify\Core\Module\Catalogue\Http\State\ProgrammeOutlineProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/programmes/{id}/outline',
        name: 'calendify_programme_outline',
        provider: ProgrammeOutlineProvider::class,
        openapi: new Operation(
            description: 'Current independently readable undated programme entries. Category/location/title criteria and rank apply before pagination; filterOptions exposes only choices assigned to readable entries across the complete outline, independently of the selected page. Logical days remain relative; absolute dates/timezone windows are refused. Private/no-store. Current strict/live policies and complete canonical evaluation apply; no account selector, inferred start or participant details. JSON/XML include filterOptions.categories/locations with public UUID and localized label only.',
            parameters: [
                new Parameter('locale', 'query', 'Effective requested/base/default field-language fallback.', schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en']),
                new Parameter('q', 'query', 'Literal localized entry-title phrase, maximum 200 Unicode characters, normalized query whitespace and Unicode case folding. No wildcard/query language, occurrence overlay or inferred personal start.', schema: ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_TEXT_LENGTH]),
                new Parameter('filterOptions', 'query', 'Current categories/locations of all independently readable outline entries, before criteria and pagination.', schema: ['type' => 'string', 'enum' => ['0', '1'], 'default' => '0']),
                new Parameter('category[]', 'query', 'Direct readable-entry category UUIDs; singular or flat array, OR within a set, AND between criteria. No collection inheritance or hidden vocabulary.', schema: ['type' => 'array', 'maxItems' => OccurrenceFilters::MAX_VALUES, 'items' => ['type' => 'string', 'format' => 'uuid']]),
                new Parameter('location[]', 'query', 'Direct readable-entry location UUIDs; singular or flat array, OR within a set, AND between criteria. No collection inheritance or hidden vocabulary.', schema: ['type' => 'array', 'maxItems' => OccurrenceFilters::MAX_VALUES, 'items' => ['type' => 'string', 'format' => 'uuid']]),
                new Parameter('sort', 'query', 'date orders logical programme day/clock/placement, without invented dates. relevance and popular use the same literal localized title and distinct active-human content favorite rules as dated collection reads, then logical day/identity ties.', schema: ['type' => 'string', 'enum' => ['date', 'relevance', 'popular'], 'default' => 'date']),
                new Parameter('limit', 'query', schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => OccurrenceQuery::MAX_PAGE_SIZE, 'default' => 25]),
                new Parameter('cursor', 'query', 'Opaque current programme/actor/query/policy-bound continuation.', schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_CURSOR_LENGTH]),
            ],
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class ProgrammeOutlineResource
{
    /** @param array<string,mixed> $programme
     * @param list<array<string,mixed>> $items
     * @param array<string,mixed> $readPolicy
     * @param array<string,list<array{id:string,label:string}>> $filterOptions
     */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public array $programme,
        public string $visibility,
        public int $subscriberCount,
        public array $items,
        public ?string $nextCursor,
        public string $locale,
        public array $readPolicy,
        public array $filterOptions,
    ) {}

    public static function from(ProgrammeOutline $page): self
    {
        return new self(
            (string) $page->programme->id,
            self::publication($page->programme, $page->locale),
            $page->visibility,
            $page->subscriberCount,
            array_map(static fn(ProgrammeOutlineItem $item): array => [
                'publication' => self::publication($item->publication, $page->locale),
                'placementPath' => $item->placementPath,
                'series' => null === $item->series ? null : (string) $item->series,
                'programmeDay' => $item->programmeDay,
                'clock' => $item->clock,
                'shape' => $item->shape,
                'elapsedShiftSeconds' => $item->elapsedShiftSeconds,
                'startDependent' => $item->startDependent,
            ], $page->items),
            $page->nextCursor,
            $page->locale,
            $page->readPolicy->describe(),
            $page->filterOptions,
        );
    }

    /** @return array<string,mixed> */
    private static function publication(PublicationProjection $view, string $locale): array
    {
        return [
            'id' => (string) $view->id,
            'type' => $view->type,
            'typeAvailable' => $view->typeAvailable,
            'version' => $view->version,
            'title' => $view->title,
            'summary' => $view->summary,
            'body' => $view->body,
            'textLocales' => $view->textLocales,
            'cover' => null === $view->cover ? null : OccurrencePageValues::media($view->cover),
            'categories' => array_map(
                static fn(Category $category): array => [
                    'id' => (string) $category->id,
                    'label' => $category->details->labelFor($locale),
                ],
                $view->categories,
            ),
            'visibility' => $view->visibility,
            'subscriberCount' => $view->subscriberCount,
            'publisher' => null === $view->publisher
                ? null
                : [
                    'id' => (string) $view->publisher->id,
                    'name' => $view->publisher->name,
                ],
        ];
    }
}

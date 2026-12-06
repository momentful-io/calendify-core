<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Api\Publishing\Dto\CatalogueItem;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\Category;
use Calendify\Core\Module\Calendar\Http\Serializer\OccurrencePageValues;
use Calendify\Core\Module\Catalogue\Http\State\CataloguePageProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/catalogue',
        name: 'calendify_catalogue_page',
        provider: CataloguePageProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['catalogue'], 'description' => 'discovery.catalogue.description', 'response' => 'catalogue_page']],
        openapi: new Operation(
            summary: 'Search current publication and publisher identities',
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class CataloguePageResource
{
    /** @param list<array{id:string,kind:string,type:?string,title:string,summary:?string,titleLocale:?string,version:string,visibility?:string,mainCollection?:?array{id:string,kind:string,type:string,title:?string,titleLocale:?string},categories:list<array{id:string,label:string}>,location:?array{id:string,label:string,city:string},locationType?:string,virtualLocationName?:?string,virtualLocationUrl?:?string,publisher:?array{id:string,name:string},subscriberCount:?int,cover:?array<string,mixed>,firstAppointment:?array{shape:string,start_date:?string,end_date:?string,start_utc:?string,end_utc:?string}}> $items */
    public function __construct(
        public array $items,
        public int $total,
        public ?string $nextCursor,
        public string $locale,
        public bool $totalIsLowerBound = false,
        public ?int $page = null,
        public int $totalCap = 1000,
    ) {}

    public static function from(CataloguePage $page): self
    {
        return new self(
            self::values($page->items, $page->locale),
            $page->total,
            $page->nextCursor,
            $page->locale,
            $page->totalIsLowerBound,
            $page->page,
            $page->totalCap,
        );
    }

    /** @param list<CatalogueItem> $items
     * @return list<array{id:string,kind:string,type:?string,title:string,summary:?string,titleLocale:?string,version:string,visibility?:string,mainCollection?:?array{id:string,kind:string,type:string,title:?string,titleLocale:?string},categories:list<array{id:string,label:string}>,location:?array{id:string,label:string,city:string},locationType?:string,virtualLocationName?:?string,virtualLocationUrl?:?string,publisher:?array{id:string,name:string},subscriberCount:?int,cover:?array<string,mixed>,firstAppointment:?array{shape:string,start_date:?string,end_date:?string,start_utc:?string,end_utc:?string}}>
     */
    public static function values(array $items, string $locale): array
    {
        return array_map(static fn(CatalogueItem $item): array
            => [
                'id' => (string) $item->id,
                'kind' => $item->kind,
                'type' => $item->type,
                'title' => $item->title,
                'summary' => $item->summary,
                'titleLocale' => $item->titleLocale,
                'version' => $item->version,
                'categories' => array_map(
                    static fn(Category $category): array => [
                        'id' => (string) $category->id,
                        'label' => $category->details->labelFor($locale),
                    ],
                    $item->categories,
                ),
                'firstAppointment' => $item->firstAppointment?->columns(),
                'publisher' => null === $item->publisher
                    ? null
                    : [
                        'id' => (string) $item->publisher->id,
                        'name' => $item->publisher->name,
                    ],
                'subscriberCount' => $item->subscriberCount,
                'cover' => null === $item->cover ? null : OccurrencePageValues::media($item->cover),
                'location' => null === $item->location
                    ? null
                    : [
                        'id' => (string) $item->location->id,
                        'label' => $item->location->details->label,
                        'city' => $item->location->details->city,
                    ],
            ]
            + (null === $item->visibility
                ? []
                : [
                    'visibility' => $item->visibility,
                    'mainCollection' => null === $item->mainCollection
                        ? null
                        : [
                            'id' => (string) $item->mainCollection->id,
                            'kind' => $item->mainCollection->kind->value,
                            'type' => $item->mainCollection->type,
                            'title' => $item->mainCollection->title,
                            'titleLocale' => $item->mainCollection->titleLocale,
                        ],
                ])
            + (null === $item->locationType
                ? []
                : [
                    'locationType' => $item->locationType,
                    'virtualLocationName' => $item->virtualLocationName,
                    'virtualLocationUrl' => $item->virtualLocationUrl,
                ]), $items);
    }
}

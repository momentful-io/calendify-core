<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Catalogue\Http\State\DiscoveryPageProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/discovery/{section}',
        name: 'calendify_discovery_page',
        provider: DiscoveryPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
        openapi: new Operation(
            description: 'Read one enabled fixed discovery selection through the shared current-authorized catalogue. Locale, bounded limit, signed cursor and stable random seed are client choices; fixed filters, resource kinds and ranking cannot be overridden. Public collection subscriber counts and independently readable publisher captions never reveal private preferences/owners. Random sections require a retained16..64-character ASCII seed. Section/provider/configuration/query/actor/current visible context binds continuation. Disabled/unknown sections return opaque 404; unsupported configured capability returns 503. Current rights/filter/rank/count/page precede output, never UI filtering. limit 1..100 may differ from UI defaults. JSON/XML share section/items/total/nextCursor/locale. Unknown/nested/duplicate fields, GET bodies and entity preconditions refuse. Private/no-store.',
            parameters: [
                new Parameter('locale', 'query', schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en']),
                new Parameter('exclude', 'query', schema: ['type' => 'string', 'description' => 'Comma-separated public UUIDs to exclude before count/order/page, without granting access or looking them up as roots. Library accepts at most 3200 identities; HTTP is additionally bounded by the 8KiB whole query. Retain the canonical exclusion set and seed with continuation. Random requires readable current/future appointments and ordinary collection types; default programme selection uses installed personally-startable type flags.']),
                new Parameter('timezone', 'query', schema: ['type' => 'string', 'description' => 'IANA viewer timezone for current/future availability and date ordering; UTC unless fixed by the section. Retain with continuation.']),
                new Parameter('language', 'query', schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'description' => 'Preferred interface language for Recent/Popular main-language grouping, independent of locale for returned text. Defaults to locale. Six tiers: interface/installation-default/other with current/future readable appointments, then the same three without. Main collection language determines the tier; requested translations do not. Creation/subscriber ranking follows within each tier. Retain language with continuation.']),
                new Parameter('limit', 'query', schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => CatalogueQuery::MAX_PAGE_SIZE]),
                new Parameter('cursor', 'query', schema: ['type' => 'string', 'maxLength' => CatalogueQuery::MAX_CURSOR_LENGTH]),
                new Parameter('page', 'query', schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => CatalogueQuery::MAX_PAGE, 'description' => 'Numbered page alternative to cursor. Capped total metadata does not truncate result access.']),
                new Parameter('seed', 'query', schema: ['type' => 'string', 'minLength' => CatalogueQuery::SEED_MIN_LENGTH, 'maxLength' => CatalogueQuery::SEED_MAX_LENGTH, 'pattern' => '^' . CatalogueQuery::SEED_PATTERN . '$']),
            ],
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class DiscoveryPageResource
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $section,
        public array $items,
        public int $total,
        public ?string $nextCursor,
        public string $locale,
        public bool $totalIsLowerBound = false,
        public int $totalCap = 1000,
        public ?int $page = null,
    ) {}

    public static function from(string $section, CataloguePageResource $page): self
    {
        return new self(
            $section,
            $page->items,
            $page->total,
            $page->nextCursor,
            $page->locale,
            $page->totalIsLowerBound,
            $page->totalCap,
            $page->page,
        );
    }
}

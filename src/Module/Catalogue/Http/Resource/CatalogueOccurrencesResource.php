<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Catalogue\Http\State\CatalogueOccurrencesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/catalogue/occurrences',
        formats: ['json' => ['application/json'], 'xml' => ['application/xml']],
        output: false,
        serialize: false,
        name: 'calendify_catalogue_occurrences',
        provider: CatalogueOccurrencesProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['catalogue_calendar'], 'response' => 'catalogue_calendar_page']],
        openapi: new Operation(
            summary: 'Read the complete matching catalogue as a bounded calendar',
            description: 'All supported catalogue identity predicates combine before absolute occurrence expansion, independently of identity pagination/ranking. Matching contents supply their appointments; matching collections supply current independently readable descendants. Deduplicate original occurrence identities across roots/direct matches, then apply occurrence filters and common viewer chronology before paging. Identity date criteria also constrain emitted appointments. Publishers/undated identities/unanchored relative programmes have no invented global dates; use identity views or current personal-run APIs. windowFrom/windowUntil are a separate half-open occurrence window, maximum %max_window_days% days, default %default_window_days% days; both or neither. pageSize 1..100 and after control occurrence pages; identity limit/cursor, collectionWindow and temporal=auto refuse. matchedIdentities reports observed matching identities, independently of occurrence count. Current authorization, both freshness/pagination policies and complete canonical evaluation remain; incomplete evaluation refuses the whole page. Root/filter/type/window/actor bind continuation; non-search strict restart additionally binds current visible source. Nonempty q uses native convenience continuation, with no frozen native corpus/ranks or exhaustive search guarantee. Private/no-store, no entity preconditions or GET body. JSON/XML share the same lossless authored-field codec and calendar item contract.',
        ),
    ),
], paginationEnabled: false)]
final readonly class CatalogueOccurrencesResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

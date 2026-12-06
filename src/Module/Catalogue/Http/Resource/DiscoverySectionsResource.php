<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Catalogue\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Module\Catalogue\Http\State\DiscoveryPageProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/discovery',
        name: 'calendify_discovery_sections',
        provider: DiscoveryPageProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
        openapi: new Operation(
            description: 'Enabled configured discovery keys, localized titles, default page size, random-seed and static account requirements only. No disabled sections, installed provider/package catalogue or fixed private reference metadata. Closed locale-only query; GET bodies and entity preconditions refuse. Private/no-store JSON/XML.',
            parameters: [
                new Parameter('locale', 'query', schema: ['type' => 'string', 'maxLength' => OccurrenceQuery::MAX_LOCALE_LENGTH, 'default' => 'en']),
            ],
        ),
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class DiscoverySectionsResource
{
    /** Public configured labels only; no filter UUIDs, provider/package identities or disabled sections.
     * @param list<array{key:string,title:string,pageSize:int,requiresSeed:bool,requiresAccount:bool}> $sections
     */
    public function __construct(public array $sections, public string $locale) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Calendar\Http\State\CollectionOccurrencesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/collections/{id}/occurrences',
        formats: ['json' => ['application/json'], 'xml' => ['application/xml']],
        output: false,
        serialize: false,
        name: 'calendify_collection_occurrences',
        provider: CollectionOccurrencesProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['calendar'], 'summary' => 'temporal.calendar.summary', 'response' => 'calendar_page']],
        openapi: new Operation(
            description: 'Current Core authorization and complete temporal evaluation precede page output. Calendify-Freshness, Calendify-Pagination and Calendify-Read-Checks response headers report trusted configuration. Ordinary displays use nonlocking autocommit SELECTs and can observe commits between SELECTs. Default live_keyset uses current eligible data after the full key; strict_restart applies relevant semantic witnesses to non-search temporal continuation. Nonempty q uses native convenience continuation under both pagination settings and permits concurrent omissions/movement/staleness. Policy/query/root mismatches require restart in both. Unsupported fields, nested filter values, mixed array syntax and duplicate scalar query fields reject. Exhausted evaluation returns 503/evaluation.incomplete without partial items; complete empty output is200. XML preserves nulls, forbidden strings through explicit base64 and carriage returns. Conditional reads revalidate the current representation.',
        ),
    ),
    new Get(
        uriTemplate: '/collections/{id}/history',
        formats: ['json' => ['application/json'], 'xml' => ['application/xml']],
        output: false,
        serialize: false,
        name: 'calendify_collection_history',
        provider: CollectionOccurrencesProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'parameters' => ['calendar_history'], 'response' => 'history_page']],
        openapi: new Operation(
            summary: 'Read completed calendar history, newest first',
            description: 'Continuous current-authorized fixed DATE/UTC history without a lower date horizon or mandatory period selection. Same stable targets, viewer-start/full-identity ordering, ordinary metadata/favorite filters and trusted freshness/pagination policies. Carry history.asOf, zone, locale, page size and filters on continuation; nextCursor goes older, previousCursor goes newer. Unknown ends are not completed. Moved/included/excluded fixed occurrences use the ordinary exception policy. Stored recurring or other unsupported readable rules return 503/capability.unavailable instead of an incomplete success; finite-period occurrence reads remain available. Evaluation exhaustion returns 503/evaluation.incomplete without partial items. No totals, offsets, frozen permission snapshot or historical cache expansion. Closed grammar; query/root/policy mismatch requires restart.',
        ),
    ),
], paginationEnabled: false)]
final readonly class CollectionOccurrencesResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Module\Catalogue\Http\Resource\CataloguePageResource;
use Calendify\Core\Module\Publishing\Http\State\RelatedEntriesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/entries/{id}/relations/{relation}',
        openapi: new Operation(
            summary: 'Read related event cards or their incoming predecessors',
            description: 'Ordinary independent current read permissions on the root and every related event. Shared chronological date ordering and authenticated continuation. No private count, hidden continuation or directory capability is exposed. private/no-store.',
            parameters: [
                new Parameter('relation', 'path', 'Stored event relation kind.', true, schema: [
                    'type' => 'string',
                    'enum' => ['follow-up', 'substitute'],
                ]),
                new Parameter(
                    'incoming',
                    'query',
                    'Read events referring to this event instead of its targets.',
                    false,
                    schema: ['type' => 'boolean', 'default' => false],
                ),
                new Parameter('locale', 'query', 'Requested display language.', false, schema: [
                    'type' => 'string',
                    'maxLength' => 35,
                ]),
                new Parameter(
                    'cursor',
                    'query',
                    'Opaque continuation from the preceding page.',
                    false,
                    schema: ['type' => 'string', 'maxLength' => 4096],
                ),
                new Parameter('limit', 'query', 'Page size, default 20.', false, schema: [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 100,
                ]),
            ],
        ),
        name: 'calendify_entry_relations',
        provider: RelatedEntriesProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional']],
    ),
],
    normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class RelatedEntriesResource
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(
        public array $items,
        public int $total,
        public ?string $nextCursor,
        public string $locale,
        public bool $totalIsLowerBound = false,
        public int $totalCap = 1000,
    ) {}

    public static function from(CataloguePage $page): self
    {
        return new self(
            CataloguePageResource::values($page->items, $page->locale),
            $page->total,
            $page->nextCursor,
            $page->locale,
            $page->totalIsLowerBound,
            $page->totalCap,
        );
    }
}

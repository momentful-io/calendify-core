<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Importing\Http\State\BulkImportProcessor;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/import-sources/{id}/bulk',
        status: 207,
        openapi: new Operation(
            description: 'Ordered complete publication units, each atomic through Core; put a programme and all of its entries in one unit. Independent validation/local-edit failures retain other committed units. Explicit sourceVersion body CAS; entity condition headers are unsupported and stale versions are never silently rebased. Up to 100 units/1000 graphs and 1MiB per request; split larger datasets at complete-unit boundaries. Stable source-scoped external keys support changed-only retries; omitted units imply no deletion or source completion. Optional non-null editorial metadata is applied; empty people/category selections clear them, omissions preserve them. Canonical context keys identify the required source-owned parent; session and entry times must already be normalized. JSON payloads are objects; XML payloads contain escaped JSON object text.',
        ),
        input: BulkImportInput::class,
        read: false,
        name: 'calendify_import_bulk',
        processor: BulkImportProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class BulkImportResource
{
    /** @param list<array<string,mixed>> $results */
    public function __construct(
        public string $id,
        public string $sourceVersion,
        #[ApiProperty(openapiContext: [
            'type' => 'array',
            'maxItems' => 100,
            'items' => [
                'oneOf' => [
                    [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'status', 'sourceVersion', 'items'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'status' => ['type' => 'integer', 'const' => 200],
                            'sourceVersion' => ['type' => 'string'],
                            'items' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['id', 'version', 'changed', 'warnings'],
                                    'properties' => [
                                        'id' => ['type' => 'string', 'format' => 'uuid'],
                                        'version' => ['type' => 'string'],
                                        'changed' => ['type' => 'boolean'],
                                        'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'status', 'code'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'status' => ['type' => 'integer', 'minimum' => 400, 'maximum' => 599],
                            'code' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ])]
        public array $results,
    ) {}
}

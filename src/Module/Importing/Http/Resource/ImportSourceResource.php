<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use Calendify\Core\Module\Importing\Http\State\ImportSourceProcessor;
use Calendify\Core\Module\Importing\Http\State\ImportSourceProvider;

#[ApiResource(operations: [
    new Post(
        uriTemplate: '/import-sources',
        input: ImportSourceInput::class,
        read: false,
        name: 'calendify_import_source_register',
        processor: ImportSourceProcessor::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
    new Get(
        uriTemplate: '/import-sources/{id}',
        openapi: new Operation(
            description: 'Current protected source identity/version only. Requires current source/import permission; no implicit administrator/private-content access. Use version as the bulk sourceVersion body value; the read ETag is not a bulk write token.',
        ),
        name: 'calendify_import_source',
        provider: ImportSourceProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer']],
    ),
], normalizationContext: ['skip_null_values' => false], denormalizationContext: ['allow_extra_attributes' => false], paginationEnabled: false)]
final readonly class ImportSourceResource
{
    public function __construct(public string $id, public string $version) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Calendify\Core\Module\Publishing\Http\State\CollectionExportProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/collections/{id}/export.ics',
        formats: ['ics' => ['text/calendar']],
        output: false,
        serialize: false,
        name: 'calendify_collection_export_ics',
        provider: CollectionExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_ics']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/export.rss',
        formats: ['rss' => ['application/rss+xml']],
        output: false,
        serialize: false,
        name: 'calendify_collection_export_rss',
        provider: CollectionExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_rss']],
    ),
    new Get(
        uriTemplate: '/collections/{id}/export.atom',
        formats: ['atom' => ['application/atom+xml']],
        output: false,
        serialize: false,
        name: 'calendify_collection_export_atom',
        provider: CollectionExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_atom']],
    ),
], paginationEnabled: false)]
final readonly class CollectionExportResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Calendify\Core\Module\Publishing\Http\State\EntryExportProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/entries/{id}/export.ics', formats: ['ics' => ['text/calendar']],
        output: false, serialize: false, name: 'calendify_entry_export_ics', provider: EntryExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_ics']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/export.rss',
        formats: ['rss' => ['application/rss+xml']],
        output: false,
        serialize: false,
        name: 'calendify_entry_export_rss',
        provider: EntryExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_rss']],
    ),
    new Get(
        uriTemplate: '/entries/{id}/export.atom',
        formats: ['atom' => ['application/atom+xml']],
        output: false,
        serialize: false,
        name: 'calendify_entry_export_atom',
        provider: EntryExportProvider::class,
        extraProperties: ['documentation' => ['parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.publication.description', 'response' => 'export_atom']],
    ),
], paginationEnabled: false)]
final readonly class EntryExportResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

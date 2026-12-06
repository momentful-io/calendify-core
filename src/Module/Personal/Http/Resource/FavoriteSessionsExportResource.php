<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Calendify\Core\Module\Personal\Http\State\FavoriteSessionsExportProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/schedules/export.ics',
        formats: ['ics' => ['text/calendar']],
        output: false,
        serialize: false,
        name: 'calendify_agenda_export_ics',
        provider: FavoriteSessionsExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_ics']],
    ),
    new Get(
        uriTemplate: '/account/schedules/export.rss',
        formats: ['rss' => ['application/rss+xml']],
        output: false,
        serialize: false,
        name: 'calendify_agenda_export_rss',
        provider: FavoriteSessionsExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_rss']],
    ),
    new Get(
        uriTemplate: '/account/schedules/export.atom',
        formats: ['atom' => ['application/atom+xml']],
        output: false,
        serialize: false,
        name: 'calendify_agenda_export_atom',
        provider: FavoriteSessionsExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_atom']],
    ),
], paginationEnabled: false)]
final readonly class FavoriteSessionsExportResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

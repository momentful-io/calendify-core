<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunExportProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/account/programme-runs/{id}/export.ics',
        formats: ['ics' => ['text/calendar']],
        output: false,
        serialize: false,
        name: 'calendify_programme_run_export_ics',
        provider: ProgrammeRunExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_programme_run'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_ics']],
    ),
    new Get(
        uriTemplate: '/account/programme-runs/{id}/export.rss',
        formats: ['rss' => ['application/rss+xml']],
        output: false,
        serialize: false,
        name: 'calendify_programme_run_export_rss',
        provider: ProgrammeRunExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_programme_run'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_rss']],
    ),
    new Get(
        uriTemplate: '/account/programme-runs/{id}/export.atom',
        formats: ['atom' => ['application/atom+xml']],
        output: false,
        serialize: false,
        name: 'calendify_programme_run_export_atom',
        provider: ProgrammeRunExportProvider::class,
        extraProperties: ['documentation' => ['security' => 'bearer', 'parameters' => ['export_programme_run'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.personalExport.description', 'response' => 'export_atom']],
    ),
], paginationEnabled: false)]
final readonly class ProgrammeRunExportResource
{
    public function __construct(#[ApiProperty(identifier: true)] public string $id) {}
}

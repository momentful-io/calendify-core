<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Calendify\Core\Module\Personal\Http\State\PrivateFeedProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/feeds/export.ics',
        formats: ['ics' => ['text/calendar']],
        output: false,
        serialize: false,
        name: 'calendify_private_feed_ics',
        provider: PrivateFeedProvider::class,
        extraProperties: ['documentation' => ['security' => 'feed', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.privateFeed.description', 'response' => 'export_ics']],
    ),
    new Get(
        uriTemplate: '/feeds/export.rss',
        formats: ['rss' => ['application/rss+xml']],
        output: false,
        serialize: false,
        name: 'calendify_private_feed_rss',
        provider: PrivateFeedProvider::class,
        extraProperties: ['documentation' => ['security' => 'feed', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.privateFeed.description', 'response' => 'export_rss']],
    ),
    new Get(
        uriTemplate: '/feeds/export.atom',
        formats: ['atom' => ['application/atom+xml']],
        output: false,
        serialize: false,
        name: 'calendify_private_feed_atom',
        provider: PrivateFeedProvider::class,
        extraProperties: ['documentation' => ['security' => 'feed', 'parameters' => ['export_publication'], 'summary' => 'temporal.calendar.summary', 'description' => 'export.privateFeed.description', 'response' => 'export_atom']],
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class PrivateFeedExportResource {}

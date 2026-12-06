<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Http\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use Calendify\Core\Module\Calendar\Http\State\SeriesOccurrencesProvider;

#[ApiResource(operations: [
    new Get(
        uriTemplate: '/entries/{id}/series/{series}/occurrences',
        name: 'calendify_series_occurrences',
        provider: SeriesOccurrencesProvider::class,
        extraProperties: ['documentation' => ['security' => 'optional', 'append' => 'publishing.editorial.privateRead']],
        openapi: new Operation(
            description: 'Direct standalone or contextual content series evaluation. Required dateFrom (inclusive) and dateUntil (exclusive), at most %max_window_days% days, optional IANA timezone (UTC default). Same logical selection target/time as calendar evaluation, without requiring calendar membership. Current item/series authority applies; no invented personal start or parent permission.',
            parameters: [
                new Parameter('dateFrom', 'query', required: true, schema: ['type' => 'string', 'format' => 'date']),
                new Parameter('dateUntil', 'query', required: true, schema: ['type' => 'string', 'format' => 'date']),
                new Parameter('timezone', 'query', schema: ['type' => 'string', 'default' => 'UTC']),
            ],
        ),
    ),
], normalizationContext: ['skip_null_values' => false], paginationEnabled: false)]
final readonly class SeriesOccurrencesResource
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(
        public string $id,
        public string $series,
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone,
        public array $items,
    ) {}
}

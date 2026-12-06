<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

/** Search occurrence page, without a fabricated editorial root or personal-owner semantics. */
final readonly class CatalogueOccurrencePage
{
    /** @param list<array{date:string,count:int}>|null $dayCounts Current readable/filtered window totals, absent unless requested
     * @param list<OccurrenceItem> $items
     * @param array<string,mixed> $filterOptions
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone,
        public string $locale,
        public int $matchedIdentities,
        public ?ReadPolicy $readPolicy = null,
        public array $filterOptions = [],
        public ?string $temporalFilter = null,
        public ?OccurrenceQuery $query = null,
        public ?array $dayCounts = null,
    ) {}
}

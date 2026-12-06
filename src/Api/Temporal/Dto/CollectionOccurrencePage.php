<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\Publishing\Dto\PublicationProjection;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;

/** No hidden total or offset. Continuation follows the effective trusted read policy. */
final readonly class CollectionOccurrencePage
{
    /** @param list<array{date:string,count:int}>|null $dayCounts Current readable/filtered window totals, absent unless requested
     * @param list<OccurrenceItem> $items
     * @param array<string,mixed> $filterOptions Current authorized window choices, never a hidden total
     */
    public function __construct(
        public PublicationProjection $collection,
        public array $items,
        public ?string $nextCursor,
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone,
        public string $locale,
        public ?ReadPolicy $readPolicy = null,
        public array $filterOptions = [],
        public ?string $temporalFilter = null,
        public ?OccurrenceQuery $query = null,
        public ?array $dayCounts = null,
    ) {}
}

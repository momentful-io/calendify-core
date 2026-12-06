<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Extension\Contract\Discovery\DiscoveryPage;

/** One authorized identity page. Native search totals are capped observations/lower bounds, not a frozen corpus count. */
final readonly class CataloguePage implements DiscoveryPage
{
    /** @param list<CatalogueItem> $items */
    public function __construct(
        public array $items,
        public int $total,
        public ?string $nextCursor,
        public string $locale,
        public bool $totalIsLowerBound = false,
        public ?int $page = null,
        public int $totalCap = 1000,
    ) {}
}

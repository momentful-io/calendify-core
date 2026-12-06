<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\Publishing\Dto\PublicationProjection;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;

/** A complete current-authorized page, not a whole-history snapshot or a hidden total. */
final readonly class CollectionHistoryPage
{
    public string $timezone;
    public string $locale;

    /** @param list<OccurrenceItem> $items
     * @param array<string,mixed> $filterOptions
     */
    public function __construct(
        public PublicationProjection $collection,
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        public OccurrenceHistoryQuery $query,
        public ?ReadPolicy $readPolicy = null,
        public array $filterOptions = [],
    ) {
        $this->timezone = $query->timezone;
        $this->locale = $query->locale;
    }
}

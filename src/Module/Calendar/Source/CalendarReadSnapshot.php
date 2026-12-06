<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** @internal Page values and source context for the current authorized read; ordinary reads hold no SQL source locks. */
final readonly class CalendarReadSnapshot
{
    public DateTimeImmutable $now;

    /**
     * @param list<TemporalOccurrence> $occurrences Materialized reference
     * @param array{list<TemporalOccurrence>, ?OccurrenceOrderKey}|null $selectedPage Provisional until the complete current context is checked
     */
    public function __construct(
        public array $occurrences,
        public CalendarReadContext $context,
        public Connection $connection,
        public ?array $selectedPage = null,
        ?DateTimeImmutable $now = null,
        public bool $fixedOriginals = false,
    ) {
        $this->now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function referenceTime(): DateTimeImmutable
    {
        return $this->now;
    }
}

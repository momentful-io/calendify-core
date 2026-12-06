<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use SplHeap;

/** @extends SplHeap<array{OccurrenceOrderKey, TemporalOccurrence}>
 * @internal
 */
final class CalendarCandidateHeap extends SplHeap
{
    public function __construct(private readonly bool $descending = false) {}

    protected function compare(mixed $value1, mixed $value2): int
    {
        return ($this->descending ? -1 : 1) * $value1[0]->compare($value2[0]);
    }
}

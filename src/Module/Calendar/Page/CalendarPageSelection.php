<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;

/** @internal A bounded provisional prefix. No result is released before full source/context validation. */
final readonly class CalendarPageSelection
{
    private CalendarCandidateHeap $heap;

    public function __construct(private int $size, bool $descending = false)
    {
        $this->heap = new CalendarCandidateHeap($descending);
    }

    /** @param list<array{OccurrenceOrderKey, TemporalOccurrence}> $candidates Exact prefix of at least size+1, unless this source batch is exhausted */
    public function offer(array $candidates): void
    {
        foreach ($candidates as $candidate) {
            $this->heap->insert($candidate);
            if ($this->heap->count() > $this->size + 1) {
                $this->heap->extract();
            }
        }
    }

    /** @return array{list<TemporalOccurrence>, ?OccurrenceOrderKey} */
    public function finish(bool $retainExtra = false): array
    {
        $rows = [];
        while (!$this->heap->isEmpty()) {
            $rows[] = $this->heap->extract();
        }
        $rows = array_reverse($rows);
        $more = \count($rows) > $this->size;
        $page = \array_slice($rows, 0, $this->size + (int) $retainExtra);

        return [
            array_map(static fn(array $row): TemporalOccurrence => $row[1], $page),
            $more ? $page[$this->size - 1][0] : null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Window;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Generator;

/** Viewer-day placement and totals share exact DATE/UTC window truth, including skipped days.
 * Range differences count N occurrences over D days in O(N log D + D), without expanding spans.
 */
final readonly class ViewerDays
{
    /** @var list<string> */
    public array $dates;
    /** @var list<string> UTC midnight boundaries, including the exclusive upper bound. */
    private array $utc;

    public function __construct(private ViewerWindow $window)
    {
        $dates = $utc = [];
        $resolver = new LocalTimeResolver();
        for (
            $day = $window->evaluation->dateFrom; (string) $day
        < (string) $window->evaluation->dateUntil; $day = $day->plusDays(1)
        ) {
            $utc[] = $resolver->startOfDate($day, $window->zone)->format('Y-m-d H:i:s.u');
            $dates[] = (string) $day;
        }
        $utc[] = $window->utcUntil->format('Y-m-d H:i:s.u');
        $this->dates = $dates;
        $this->utc = $utc;
    }

    /** @return Generator<int> Day indices for display; authored DATE truth includes a skipped date. */
    public function placements(OccurrenceTime $time): Generator
    {
        $range = $this->range($time);
        if (null === $range) {
            return;
        }
        for ($index = $range[0]; $index <= $range[1]; ++$index) {
            if ('zoned' !== $time->shape || $this->utc[$index] < $this->utc[$index + 1]) {
                yield $index;
            }
        }
    }

    /** Inclusive day-index range, clamped to the already admitted window.
     * @return array{int,int}|null
     */
    private function range(OccurrenceTime $time): ?array
    {
        if (!$this->window->contains($time)) {
            return null;
        }
        $zoned = 'zoned' === $time->shape;
        $bounds = $zoned ? $this->utc : $this->dates;
        $start = $zoned ? $time->startUtc : $time->startDate;
        $end = $zoned ? $time->endUtc : $time->endDate;
        $first = max(0, $this->bound($bounds, (string) $start, true) - 1);
        $last = null === $end ? $first : min(\count($this->dates) - 1, $this->bound($bounds, $end, false) - 1);

        return [$first, $last];
    }

    /** @param list<string> $values Sorted canonical civil dates or UTC instants. */
    private function bound(array $values, string $needle, bool $upper): int
    {
        $low = 0;
        $high = \count($values);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($values[$middle] < $needle || ($upper && $values[$middle] === $needle)) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /** Already authorized logical occurrences, not identities or source records.
     * @param iterable<OccurrenceTime> $times
     *
     * @return list<array{date:string,count:int}>
     */
    public function counts(iterable $times): array
    {
        $length = \count($this->dates);
        $civil = $clocked = array_fill(0, $length + 1, 0);
        foreach ($times as $time) {
            $range = $this->range($time);
            if (null === $range) {
                continue;
            }
            if ('zoned' === $time->shape) {
                ++$clocked[$range[0]];
                --$clocked[$range[1] + 1];
            } else {
                ++$civil[$range[0]];
                --$civil[$range[1] + 1];
            }
        }
        $result = [];
        $dateCount = $utcCount = 0;
        foreach ($this->dates as $index => $date) {
            $dateCount += $civil[$index];
            $utcCount += $clocked[$index];
            $result[] = [
                'date' => $date,
                'count' => $dateCount + ($this->utc[$index] < $this->utc[$index + 1] ? $utcCount : 0),
            ];
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ViewerDays;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewerDaysTest extends TestCase
{
    /** @return iterable<string,array{string,string,string,list<OccurrenceTime>}> */
    public static function windows(): iterable
    {
        $ordinary = [
            OccurrenceTime::date('2026-10-30', '2026-11-03'),
            OccurrenceTime::date('2026-11-02', null, true),
            OccurrenceTime::date('2026-11-01', '2026-11-03', true),
            OccurrenceTime::date('2026-11-05', '2026-11-06'),
            OccurrenceTime::utc('2026-10-31 23:00:00', '2026-11-02 00:00:00'),
            OccurrenceTime::utc('2026-11-01 00:00:00', null),
            OccurrenceTime::utc('2026-11-01 23:59:59.999999', '2026-11-02 00:00:00.000001'),
            OccurrenceTime::utc('2026-11-04 00:00:00', null),
        ];
        foreach (['UTC', 'Europe/Berlin', 'America/New_York', 'Pacific/Honolulu'] as $zone) {
            yield $zone => ['2026-11-01', '2026-11-04', $zone, $ordinary];
        }
        yield 'spring DST' => [
            '2026-03-28',
            '2026-03-31',
            'Europe/Berlin',
            [
                OccurrenceTime::utc('2026-03-28 23:00:00', '2026-03-29 22:00:00'),
                OccurrenceTime::date('2026-03-29', '2026-03-30'),
                OccurrenceTime::utc('2026-03-29 22:00:00', null),
            ],
        ];
        yield 'midnight fold' => [
            '2020-10-31',
            '2020-11-03',
            'America/Havana',
            [
                OccurrenceTime::utc('2020-11-01 04:30:00', '2020-11-01 05:30:00'),
                OccurrenceTime::date('2020-11-01', '2020-11-02'),
            ],
        ];
        yield 'wholly skipped date retains DATE truth' => [
            '2011-12-29',
            '2012-01-01',
            'Pacific/Apia',
            [
                OccurrenceTime::date('2011-12-30', '2011-12-31'),
                OccurrenceTime::date('2011-12-30', null, true),
                OccurrenceTime::utc('2011-12-29 10:00:00', '2011-12-31 10:00:00'),
            ],
        ];
        yield 'only skipped date' => [
            '2011-12-30',
            '2011-12-31',
            'Pacific/Apia',
            [
                OccurrenceTime::date('2011-12-30', '2011-12-31'),
                OccurrenceTime::utc('2011-12-30 10:00:00', null),
            ],
        ];
        yield 'last supported exclusive date' => [
            '9999-12-30',
            '9999-12-31',
            'UTC',
            [OccurrenceTime::date('9999-12-30', '9999-12-31')],
        ];
    }

    /** Compare the range-difference algorithm with independent ordinary per-day admission.
     * @param list<OccurrenceTime> $times
     */
    #[DataProvider('windows')]
    public function testCountsAndPlacementsMatchIndependentDayWindows(
        string $from,
        string $until,
        string $zone,
        array $times,
    ): void {
        $window = ViewerWindow::create(
            CivilDate::fromString($from),
            CivilDate::fromString($until),
            new DateTimeZone($zone),
        );
        $days = new ViewerDays($window);
        $expected = $placements = [];
        foreach ($days->dates as $index => $date) {
            $date = CivilDate::fromString($date);
            $day = ViewerWindow::create($date, $date->plusDays(1), new DateTimeZone($zone));
            $count = 0;
            foreach ($times as $position => $time) {
                if ($day->contains($time)) {
                    ++$count;
                    $placements[$position][] = $index;
                }
            }
            $expected[] = ['date' => (string) $date, 'count' => $count];
        }
        self::assertSame($expected, $days->counts($times));
        foreach ($times as $position => $time) {
            self::assertSame($placements[$position] ?? [], iterator_to_array($days->placements($time), false));
        }
    }

    public function testLongSpansCountWithoutExpandingEveryOccurrenceAcrossEveryDay(): void
    {
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-01-01'),
            CivilDate::fromString('2027-01-01'),
            new DateTimeZone('UTC'),
        );
        $days = new ViewerDays($window);
        $counts = $days->counts(array_fill(0, 10000, OccurrenceTime::date('2025-01-01', '2028-01-01')));
        self::assertCount(365, $counts);
        self::assertSame([10000], array_values(array_unique(array_column($counts, 'count'))));
    }
}

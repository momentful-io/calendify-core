<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Calendar;

use ArrayIterator;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Page\CalendarOrdering;
use Calendify\Core\Module\Calendar\Page\CalendarPageSelection;
use Calendify\Core\Module\Calendar\Page\OrderedOccurrenceMerge;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\TestCase;

final class OrderedCalendarPageTest extends TestCase
{
    public function testCollectsTheWholeEqualTimeBucketAcrossStreamsBeforeTakingAPrefix(): void
    {
        $one = [];
        $two = [];
        $expected = [];
        for ($i = 1; $i <= 120; ++$i) {
            $item = $this->item($i, OccurrenceTime::date('2026-11-01', '2026-11-02'));
            $expected[(string) $item->target->series] = hash('sha256', '["' . $item->target->series . '","unit"]');
            if ($i <= 60) {
                $one[] = $item;
            } else {
                $two[] = $item;
            }
        }
        $one[] = $this->item(121, OccurrenceTime::date('2026-11-02', '2026-11-03'));
        $one[] = $this->item(122, OccurrenceTime::date('2026-11-03', '2026-11-04'));
        $two[] = $this->item(123, OccurrenceTime::date('2026-11-02', '2026-11-03'));
        $two[] = $this->item(124, OccurrenceTime::date('2026-11-03', '2026-11-04'));
        $streams = [new ArrayIterator($one), new ArrayIterator($two)];
        $rows = (new OrderedOccurrenceMerge($streams, $this->window()))->candidates(null, 4);
        asort($expected, \SORT_STRING);
        self::assertSame(
            \array_slice(array_keys($expected), 0, 4),
            array_map(static fn(array $row): string => (string) $row[1]->target->series, $rows),
        );
        self::assertSame(60, $streams[0]->key());
        self::assertSame(60, $streams[1]->key());
    }

    private function item(int $id, OccurrenceTime $time): TemporalOccurrence
    {
        return new TemporalOccurrence(
            SelectionTarget::occurrence(
                Identity::fromString('a0000000-0000-4000-8000-000000000001'),
                Identity::fromString(sprintf('b0000000-0000-4000-8000-%012x', $id)),
                'unit',
            ), $time,
        );
    }

    private function window(
        string $from = '2026-11-01',
        string $until = '2026-11-08',
        string $zone = 'UTC',
    ): ViewerWindow {
        return ViewerWindow::create(
            CivilDate::fromString($from),
            CivilDate::fromString($until),
            new DateTimeZone($zone),
        );
    }

    public function testBatchPrefixesSelectTheGlobalPageAndRetainOneMoreCandidate(): void
    {
        $window = $this->window();
        $selection = new CalendarPageSelection(2);
        $first = [
            $this->item(1, OccurrenceTime::date('2026-11-01', '2026-11-02')),
            $this->item(2, OccurrenceTime::date('2026-11-03', '2026-11-04')),
        ];
        $second = [
            $this->item(3, OccurrenceTime::date('2026-10-01', '2026-12-01')),
            $this->item(4, OccurrenceTime::date('2026-11-02', '2026-11-03')),
        ];
        foreach ([$first, $second] as $items) {
            $selection->offer((new OrderedOccurrenceMerge([new ArrayIterator($items)], $window))->candidates(null, 3));
        }
        [$page, $after] = $selection->finish();
        self::assertSame([$second[0], $first[0]], $page);
        self::assertNotNull($after);
        self::assertSame(bin2hex($first[0]->target->digest()), $after->position()['key']);
    }

    public function testContinuationKeepsLaterIdentitiesInsideTheSameBucket(): void
    {
        $window = $this->window();
        $items = array_map(
            fn(int $id): TemporalOccurrence => $this->item($id, OccurrenceTime::date('2026-11-01', '2026-11-02')),
            range(1, 6),
        );
        usort(
            $items,
            static fn(TemporalOccurrence $a, TemporalOccurrence $b): int => strcmp(
                $a->target->digest(),
                $b->target->digest(),
            ),
        );
        $key = OccurrenceOrderKey::create($items[2]->time, $items[2]->target, new ViewerOrder($window->zone));
        $rows = (new OrderedOccurrenceMerge([new ArrayIterator(array_reverse($items))], $window))
            ->candidates(new OccurrenceContinuation('synthetic-context', $key), 4);
        self::assertSame(\array_slice($items, 3), array_column($rows, 1));
    }

    public function testSkippedCivilDateTiePrecedesTheNextDateAndUtcAtItsBoundary(): void
    {
        $window = $this->window('2011-12-30', '2012-01-01', 'Pacific/Apia');
        $skip = $this->item(1, OccurrenceTime::date('2011-12-30', '2011-12-31'));
        $next = $this->item(2, OccurrenceTime::date('2011-12-31', '2012-01-01'));
        $utc = $this->item(3, OccurrenceTime::utc('2011-12-30 10:00:00.000000', null));
        $rows = (new OrderedOccurrenceMerge([new ArrayIterator([$skip, $next]), new ArrayIterator([$utc])], $window,
        ))->candidates(null, 3);
        self::assertSame($skip, $rows[0][1]);
        self::assertSame('2011-12-30', $rows[0][0]->position()['date']);
        self::assertSame('2011-12-31', $rows[1][0]->position()['date']);
        self::assertSame('2011-12-31', $rows[2][0]->position()['date']);
        self::assertLessThanOrEqual(0, $rows[1][0]->compare($rows[2][0]));
    }

    public function testBackwardTimeFrontierFailsInsteadOfReturningASuccessfulPrefix(): void
    {
        $items = [
            $this->item(1, OccurrenceTime::date('2026-11-02', '2026-11-03')),
            $this->item(2, OccurrenceTime::date('2026-11-01', '2026-11-02')),
        ];
        $this->expectExceptionMessage('reader.unordered_candidates');
        (new OrderedOccurrenceMerge([new ArrayIterator($items)], $this->window()))->candidates(null, 1);
    }

    public function testDescendingRankPrecedesChronologyAndContinuationRetainsDateTies(): void
    {
        $window = $this->window();
        $one = $this->item(1, OccurrenceTime::date('2026-11-01', '2026-11-02'));
        $two = $this->item(2, OccurrenceTime::date('2026-11-03', '2026-11-04'));
        $three = $this->item(3, OccurrenceTime::date('2026-11-02', '2026-11-03'));
        $ranks = [
            bin2hex($one->target->digest()) => 1,
            bin2hex($two->target->digest()) => 3,
            bin2hex($three->target->digest()) => 1,
        ];
        $order = new CalendarOrdering();
        [$first, $after] = $order->page([$one, $two, $three], $window, null, 1, $ranks);
        self::assertSame([$two], $first);
        self::assertNotNull($after);
        self::assertSame('3', $after->position()['rank']);
        [$next] = $order->page([$one, $two, $three],
            $window,
            new OccurrenceContinuation('unit', OccurrenceOrderKey::fromPosition($after->position())),
            2,
            $ranks);
        self::assertSame([$one, $three], $next);
    }

    public function testSharedSeriesDigestCannotHideADifferentPublicationInEitherOrderingPath(): void
    {
        $one = $this->item(1, OccurrenceTime::date('2026-11-01', '2026-11-02'));
        $series = $one->target->series;
        self::assertNotNull($series);
        $other = new TemporalOccurrence(
            SelectionTarget::occurrence(Identity::fromString('a0000000-0000-4000-8000-000000000002'), $series, 'unit'),
            $one->time,
        );
        self::assertSame($one->target->key(), $other->target->key());
        foreach ([false, true] as $streaming) {
            $window = $this->window();
            try {
                if ($streaming) {
                    (new OrderedOccurrenceMerge([new ArrayIterator([$one]), new ArrayIterator([$other])], $window,
                    ))->candidates(null, 2);
                } else {
                    (new CalendarOrdering())->page([$one, $other], $window, null, 2);
                }
                self::fail('Different publications sharing an occurrence digest must refuse.');
            } catch (DomainException $failure) {
                self::assertSame('selection.hash_collision', $failure->getMessage());
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewerWindowTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function boundaries(): iterable
    {
        yield 'UTC' => ['2026-11-01', 'UTC', '2026-11-01T00:00:00+00:00'];
        yield 'historical offset beyond14h' => ['1800-01-01', 'Asia/Manila', '1800-01-01T15:56:08+00:00'];
        yield 'midnight gap' => ['2018-11-04', 'America/Sao_Paulo', '2018-11-04T03:00:00+00:00'];
        yield 'midnight fold' => ['2020-11-01', 'America/Havana', '2020-11-01T04:00:00+00:00'];
        yield 'whole skipped day' => ['2011-12-30', 'Pacific/Apia', '2011-12-30T10:00:00+00:00'];
        yield 'day after skip' => ['2011-12-31', 'Pacific/Apia', '2011-12-30T10:00:00+00:00'];
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function dayLengths(): iterable
    {
        yield 'spring23h' => ['2026-03-29', 'Europe/Berlin', 82800];
        yield 'autumn25h' => ['2026-10-25', 'Europe/Berlin', 90000];
        yield 'half-hour fold' => ['2026-04-05', 'Australia/Lord_Howe', 88200];
    }

    public function testStartMatchingUsesViewerMidnightAndHalfOpenCivilBoundsWithoutChangingOverlap(): void
    {
        $window = ViewerWindow::create(
            CivilDate::fromString('2026-03-29'),
            CivilDate::fromString('2026-03-30'),
            new DateTimeZone('Europe/Berlin'),
        );
        foreach (
            [
                OccurrenceTime::date('2026-03-28', '2026-03-30'),
                OccurrenceTime::date('2026-03-28', '2026-03-30', true),
                OccurrenceTime::utc('2026-03-28 22:59:59.999999', '2026-03-29 12:00:00'),
            ] as $older
        ) {
            self::assertTrue($window->contains($older));
            self::assertFalse($window->containsStart($older));
        }
        foreach (
            [
                OccurrenceTime::date('2026-03-29', '2026-03-30'),
                OccurrenceTime::date('2026-03-29', null, true),
                OccurrenceTime::utc('2026-03-28 23:00:00', '2026-03-29 12:00:00'),
                OccurrenceTime::utc('2026-03-29 21:59:59.999999', null),
            ] as $inside
        ) {
            self::assertTrue($window->containsStart($inside));
        }
        self::assertFalse($window->containsStart(OccurrenceTime::date('2026-03-30', '2026-03-31')));
        self::assertFalse($window->containsStart(OccurrenceTime::utc('2026-03-29 22:00:00', null)));
    }

    #[DataProvider('boundaries')]
    public function testMidnightPolicyUsesEarlierFoldAndFirstValidGapBoundary(
        string $date,
        string $zone,
        string $expected,
    ): void {
        $resolver = new LocalTimeResolver();
        $boundary = $resolver->startOfDate(CivilDate::fromString($date), $resolver->timezone($zone));
        self::assertSame($expected, $boundary->format('Y-m-d\TH:i:sP'));
    }

    #[DataProvider('dayLengths')]
    public function testUtcDomainFollowsMaintainedTransitionsInsteadOfAddingTwentyFourHours(
        string $date,
        string $zone,
        int $seconds,
    ): void {
        $first = CivilDate::fromString($date);
        $window = ViewerWindow::create($first, $first->plusDays(1), (new LocalTimeResolver())->timezone($zone));
        self::assertSame($seconds, $window->utcUntil->getTimestamp() - $window->utcFrom->getTimestamp());
        self::assertSame($date, (string) $window->evaluation->dateFrom);
    }

    public function testSkippedDateHasDateTruthAndNoUtcResultsDespitePositiveCacheCoverage(): void
    {
        $window = ViewerWindow::create(
            CivilDate::fromString('2011-12-30'),
            CivilDate::fromString('2011-12-31'),
            (new LocalTimeResolver())->timezone('Pacific/Apia'),
        );
        self::assertEquals($window->utcFrom, $window->utcUntil);
        self::assertGreaterThan($window->evaluation->utcFrom, $window->evaluation->utcUntil);
        self::assertTrue($window->contains(OccurrenceTime::date('2011-12-30', '2011-12-31')));
        self::assertTrue($window->contains(OccurrenceTime::date('2011-12-30', null, true)));
        self::assertFalse($window->contains(OccurrenceTime::utc('2011-12-30 10:00:00.000000', null)));
    }

    public function testSkippedDateOrderRetainsCivilTieAndDateMapIsChargedOnce(): void
    {
        $order = new ViewerOrder((new LocalTimeResolver())->timezone('Pacific/Apia'));
        $skipped = $order->key(OccurrenceTime::date('2011-12-30', '2011-12-31'));
        $next = $order->key(OccurrenceTime::date('2011-12-31', '2012-01-01'));
        self::assertSame($skipped[0], $next[0]);
        self::assertSame(0, $skipped[1]);
        self::assertLessThan($next[2], $skipped[2]);
        self::assertSame($skipped, $order->key(OccurrenceTime::date('2011-12-30', null, true)));
    }

    public function testFarFutureMicrosecondsStayDistinctWithoutFloatTimestamps(): void
    {
        $order = new ViewerOrder(new DateTimeZone('UTC'));
        $one = $order->key(OccurrenceTime::utc('9998-01-01 00:00:00.000001', null));
        $two = $order->key(OccurrenceTime::utc('9998-01-01 00:00:00.000002', null));
        self::assertSame($one[0], $two[0]);
        self::assertSame(1, $one[1]);
        self::assertSame(2, $two[1]);
    }

    public function testMinimumSqlDateKeepsAuthoredDateWhileClampingUnrepresentableUtcCoverage(): void
    {
        $window = ViewerWindow::create(
            CivilDate::fromString('1000-01-01'),
            CivilDate::fromString('1000-01-02'),
            (new LocalTimeResolver())->timezone('Etc/GMT-14'),
        );
        self::assertSame('0999-12-31 10:00:00', $window->utcFrom->format('Y-m-d H:i:s'));
        self::assertSame('1000-01-01 00:00:00', $window->evaluation->utcFrom->format('Y-m-d H:i:s'));
        self::assertTrue($window->contains(OccurrenceTime::date('1000-01-01', '1000-01-02')));
        self::assertTrue($window->contains(OccurrenceTime::utc('1000-01-01 01:00:00', null)));
    }

    public function testInitialRangeLimitRefusesBeforeTimezonePreparation(): void
    {
        try {
            ViewerWindow::create(
                CivilDate::fromString('2026-01-01'),
                CivilDate::fromString('2028-01-01'),
                new DateTimeZone('UTC'),
                31,
            );
            self::fail('Oversized initial range must fail.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('time.invalid_window', $failure->getMessage());
        }
    }
}

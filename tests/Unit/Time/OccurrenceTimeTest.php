<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class OccurrenceTimeTest extends TestCase
{
    public function testLongOverlapIsIncludedButUnknownEndIsAPointAndUntilIsExclusive(): void
    {
        $window = new ReadWindow(
            CivilDate::fromString('2026-11-01'), CivilDate::fromString('2026-11-02'),
            new DateTimeImmutable('2026-11-01T00:00:00Z'), new DateTimeImmutable('2026-11-02T00:00:00Z'),
        );
        self::assertTrue(OccurrenceTime::date('2025-01-01', '2027-01-01')->overlaps($window));
        self::assertFalse(OccurrenceTime::date('2025-01-01', null, true)->overlaps($window));
        self::assertFalse(OccurrenceTime::date('2026-10-31', '2026-11-01')->overlaps($window));
        self::assertFalse(OccurrenceTime::date('2026-11-02', '2026-11-03')->overlaps($window));
        self::assertTrue(OccurrenceTime::date('2026-11-01', null, true)->overlaps($window));
    }

    public function testFractionalUtcBoundsDoNotRoundThroughAnEpochFloat(): void
    {
        $window = new ReadWindow(
            CivilDate::fromString('9998-11-01'), CivilDate::fromString('9998-11-02'),
            new DateTimeImmutable('9998-11-01T12:00:00.000002Z'), new DateTimeImmutable('9998-11-01T12:00:00.000004Z'),
        );
        self::assertFalse(
            OccurrenceTime::utc('9998-11-01 12:00:00.000001', '9998-11-01 12:00:00.000002')->overlaps($window),
        );
        self::assertTrue(
            OccurrenceTime::utc('9998-11-01 12:00:00.000001', '9998-11-01 12:00:00.000003')->overlaps($window),
        );
        self::assertSame('9998-11-01 12:00:00.100000', OccurrenceTime::utc('9998-11-01 12:00:00.1', null)->startUtc);
    }

    public function testInvalidUtcCalendarInputIsNotNormalized(): void
    {
        $this->expectExceptionMessage('time.invalid_utc');
        OccurrenceTime::utc('2026-02-30 12:00:00', null);
    }

    public function testAllDayNeedsAnEndAndCannotBeConfusedWithUnknownClock(): void
    {
        self::assertSame('unknown', OccurrenceTime::date('2026-11-01', null, true)->shape);
        $this->expectExceptionMessage('time.all_day_end_required');
        OccurrenceTime::date('2026-11-01', null);
    }

    public function testLiveUsesInclusiveStartAndExclusiveMicrosecondEndWithoutInventingAnUnknownEnd(): void
    {
        $time = OccurrenceTime::utc('2026-11-01 10:00:00.000001', '2026-11-01 11:00:00.000001');
        self::assertSame('future', $time->stateAt(new DateTimeImmutable('2026-11-01T10:00:00.000000Z')));
        self::assertSame('live', $time->stateAt(new DateTimeImmutable('2026-11-01T10:00:00.000001Z')));
        self::assertSame('live', $time->stateAt(new DateTimeImmutable('2026-11-01T11:00:00.000000Z')));
        self::assertSame('past', $time->stateAt(new DateTimeImmutable('2026-11-01T11:00:00.000001Z')));
        self::assertSame(
            'unknown',
            OccurrenceTime::utc('2026-11-01 10:00:00', null)->stateAt(new DateTimeImmutable('2026-11-02T00:00:00Z')),
        );
    }

    public function testDateStatesRemainCivilAndDoNotBecomeClockedLiveSessions(): void
    {
        $date = OccurrenceTime::date('2026-11-01', '2026-11-02');
        $now = new DateTimeImmutable('2026-11-01T10:30:00Z');
        self::assertSame('current', $date->stateAt($now, 'UTC'));
        self::assertSame('past', $date->stateAt($now, 'Pacific/Kiritimati'));
        self::assertSame('future', $date->stateAt(new DateTimeImmutable('2026-10-31T12:00:00Z')));
        self::assertSame('unknown', OccurrenceTime::date('2026-11-01', null, true)->stateAt($now));
        self::assertSame('2026-11-01', $date->startDate);
    }
}

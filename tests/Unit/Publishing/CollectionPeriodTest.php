<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Dto\CollectionPeriod;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CollectionPeriodTest extends TestCase
{
    public function testMixedMaintainedBoundsDefineOneEnvelopeIncludingGaps(): void
    {
        $period = new CollectionPeriod(
            true,
            '2026-11-03',
            '2026-11-04',
            '2026-11-01 23:30:00.000000',
            '2026-11-02 00:00:00.000000',
        );
        self::assertSame(['2026-11-02', '2026-11-04'], $period->viewerBounds('Europe/Berlin'));
        self::assertTrue($period->activeAt(new DateTimeImmutable('2026-11-02T12:00:00Z'), 'Europe/Berlin'));
        self::assertFalse($period->activeAt(new DateTimeImmutable('2026-11-03T23:00:00Z'), 'Europe/Berlin'));
        self::assertFalse($period->activeAt(new DateTimeImmutable('2026-11-01T23:29:59Z'), 'Europe/Berlin'));
    }

    public function testViewerMidnightEndIsExclusiveAndIncompleteBoundsAreNotPartiallyPresented(): void
    {
        $period = new CollectionPeriod(
            true,
            startUtc: '2026-11-01 22:00:00.000000',
            endUtc: '2026-11-01 23:00:00.000000',
        );
        self::assertSame(['2026-11-01', '2026-11-02'], $period->viewerBounds('Europe/Berlin'));
        self::assertTrue($period->activeAt(new DateTimeImmutable('2026-11-01T22:00:00Z'), 'Europe/Berlin'));
        self::assertFalse($period->activeAt(new DateTimeImmutable('2026-11-01T23:00:00Z'), 'Europe/Berlin'));
        $incomplete = new CollectionPeriod(false, '2026-11-01', '2026-11-03');
        self::assertNull($incomplete->viewerBounds('UTC'));
        self::assertFalse($incomplete->activeAt(new DateTimeImmutable('2026-11-02T12:00:00Z'), 'UTC'));
        self::assertNull((new CollectionPeriod(true))->viewerBounds('UTC'));
    }

    public function testShortArchivedAndFutureWindowsUseTheirKnownDatesWhileLongDefaultsStayBounded(): void
    {
        $query = OccurrenceQuery::upcoming(new DateTimeImmutable('2026-10-25T12:00:00Z'), 'Europe/Berlin')
            ->withCollectionWindow();
        $short = new CollectionPeriod(
            true, startUtc: '2026-11-01 09:00:00.000000', endUtc: '2026-11-02 11:00:00.000000',
        );
        foreach (['2026-10-25T12:00:00Z', '2026-11-03T12:00:00Z'] as $now) {
            $resolved = $query->resolveCollectionWindow($short, new DateTimeImmutable($now), 366);
            self::assertSame(['2026-11-01', '2026-11-03', 'auto', false],
                [$resolved->dateFrom, $resolved->dateUntil, $resolved->filters->temporal, $resolved->collectionWindow]);
        }
        $long = new CollectionPeriod(true, '2026-01-01', '2027-01-01');
        $current = $query->resolveCollectionWindow($long, new DateTimeImmutable('2026-06-01T12:00:00Z'), 366);
        self::assertSame(['2026-06-01', '2026-08-30'], [$current->dateFrom, $current->dateUntil]);
        $archived = $query->resolveCollectionWindow($long, new DateTimeImmutable('2027-01-02T12:00:00Z'), 366);
        self::assertSame(['2026-01-01', '2026-04-01'], [$archived->dateFrom, $archived->dateUntil]);
        $limited = $query->resolveCollectionWindow($long, new DateTimeImmutable('2026-06-01T12:00:00Z'), 7);
        self::assertSame('2026-06-08', $limited->dateUntil);
    }
}

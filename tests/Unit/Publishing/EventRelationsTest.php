<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Publishing\Value\Relation\EventRelations;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;
use PHPUnit\Framework\TestCase;

final class EventRelationsTest extends TestCase
{
    public function testNamedReplacementsNormalizeIdentitiesAndKeepOmissionDistinctFromClear(): void
    {
        $one = Identity::create();
        $two = Identity::create();
        $selection = new EventRelations(['substitute' => [], 'follow-up' => [$two, $one, $two]]);
        self::assertSame(['follow-up', 'substitute'], array_keys($selection->targets));
        self::assertEqualsCanonicalizing([$one, $two], $selection->targets['follow-up']);
        self::assertSame([], $selection->targets['substitute']);
        self::assertSame([], (new EventRelations([]))->targets);
        $this->expectExceptionMessage('relation.invalid_selection');
        new EventRelations(['main-calendar' => [$one]]);
    }

    public function testLaterStartAllowsOverlapAndUsesUtcForTwoClockedEvents(): void
    {
        $source = OccurrenceTime::utc('2026-11-10 10:00:00', '2026-11-10 12:00:00');
        self::assertTrue(
            EventRelations::startsLater($source, OccurrenceTime::utc('2026-11-10 11:00:00', '2026-11-10 13:00:00')),
        );
        self::assertFalse(EventRelations::startsLater($source, $source));
        self::assertFalse(EventRelations::startsLater($source, OccurrenceTime::utc('2026-11-10 09:00:00', null)));
    }

    public function testMixedPrecisionOrdersCivilStartsWithoutConvertingDateTruthToAnInstant(): void
    {
        $date = OccurrenceTime::date('2026-11-10', '2026-11-11');
        $clock = OccurrenceTime::utc('2026-11-10 14:00:00', null);
        self::assertTrue(EventRelations::startsLater($date, $clock, 'Europe/Paris'));
        self::assertFalse(EventRelations::startsLater($clock, $date, 'Europe/Paris'));
        self::assertTrue(
            EventRelations::startsLater($clock, OccurrenceTime::date('2026-11-11', '2026-11-12'), 'Europe/Paris'),
        );
        self::assertFalse(
            EventRelations::startsLater($date, OccurrenceTime::utc('2026-11-09 15:00:00', null), 'Asia/Tokyo'),
        );
        self::assertFalse(EventRelations::startsLater($date, $date));
        self::assertNull($date->startUtc);
        self::assertSame('2026-11-10', $date->startDate);
    }
}

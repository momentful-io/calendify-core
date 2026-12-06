<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Extension\Builtin\Type\CalendarType;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Shared\Extension\TypeRegistry;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FixedTimeDefinitionTest extends TestCase
{
    public function testDateUnknownAndFoldBoundsAreExplicit(): void
    {
        self::assertSame('2026-11-02', FixedTimeDefinition::date('2026-11-01')->columns()['end_date']);
        self::assertNull(FixedTimeDefinition::date('2026-11-01', unknownTime: true)->columns()['end_date']);
        $time = FixedTimeDefinition::zoned(
            '2026-10-25T02:30:00',
            '2026-10-25T02:30:00',
            'Europe/Berlin',
            FoldPolicy::Earlier,
            FoldPolicy::Later,
            'elapsed',
        );
        self::assertSame('2026-10-25 00:30:00.000000', $time->columns()['start_utc']);
        self::assertSame('2026-10-25 01:30:00.000000', $time->columns()['end_utc']);
        self::assertNotSame($time->digest('public-time-version1'), $time->digest('public-time-version2'));
    }

    public function testGapCannotBeSilentlyNormalized(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FixedTimeDefinition::zoned('2026-03-29T02:30:00', null, 'Europe/Berlin');
    }

    public function testDuplicateTypeRegistrationFailsAtComposition(): void
    {
        $this->expectException(DomainException::class);
        new TypeRegistry([new EventType(), new CalendarType(), new EventType()]);
    }
}

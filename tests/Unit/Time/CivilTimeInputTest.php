<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CivilTimeInputTest extends TestCase
{
    /** @return list<array{array<int|string, mixed>}> */
    public static function invalidInput(): array
    {
        return [
            [['2026-11-01', '12:00', '2026-11-02']],
            [['2026-11-01', '12:00', 'wholeDay' => true]],
            [['2026-11-01', 'endTime' => '12:00']],
            [['2026-11-01', 'endDate' => '2026-10-31', 'wholeDay' => true]],
            [['2026-02-30']],
            [['2026-11-01', '25:00', 'timezone' => 'UTC']],
            [['2026-11-01', '12:61', 'timezone' => 'UTC']],
            [['2026-11-01', '12:00:00.1234567', 'timezone' => 'UTC']],
            [['2026-11-01', '12:00:00junk', 'timezone' => 'UTC']],
            [['2026-11-01', '12:00']],
            [['2026-11-01', 'durationMode' => 'elapsed']],
            [['2026-03-29', '02:30', 'timezone' => 'Europe/Berlin']],
            [['2026-10-25', '02:30', 'timezone' => 'Europe/Berlin']],
        ];
    }

    public function testInclusiveDateInputAndUnknownClockRemainDifferent(): void
    {
        $unknown = FixedTimeDefinition::fromCivilInput('2026-11-01')->columns();
        self::assertSame('unknown', $unknown['shape']);
        self::assertNull($unknown['end_date']);
        $allDay = FixedTimeDefinition::fromCivilInput('2026-11-01', wholeDay: true)->columns();
        self::assertSame('date', $allDay['shape']);
        self::assertSame('2026-11-02', $allDay['end_date']);
        $range = FixedTimeDefinition::fromCivilInput('2026-11-01', endDate: '2026-11-03', wholeDay: true)->columns();
        self::assertSame('2026-11-04', $range['end_date']);
        self::assertSame(
            '2026-11-04',
            FixedTimeDefinition::fromCivilInput('2026-11-01', endDate: '2026-11-03')->columns()['end_date'],
        );
    }

    public function testExplicitMidnightAndFractionalSecondsSurviveCivilInput(): void
    {
        $time = FixedTimeDefinition::fromCivilInput(
            '2026-11-01',
            '00:00',
            endTime: '00:30:00.123456',
            timezone: 'Europe/Berlin',
        )->columns();
        self::assertSame('zoned', $time['shape']);
        self::assertSame('2026-11-01 00:00:00.000000', $time['local_start']);
        self::assertSame('2026-11-01 00:30:00.123456', $time['local_end']);
        self::assertSame('2026-10-31 23:00:00.000000', $time['start_utc']);
        self::assertSame(
            '2026-11-01 00:00:00.123456',
            FixedTimeDefinition::fromCivilInput('2026-11-01', '00:00:00.123456', timezone: 'UTC')
                ->columns()['local_start'],
        );
    }

    public function testOvernightInputRequiresItsExplicitEndDate(): void
    {
        $time = FixedTimeDefinition::fromCivilInput(
            '2026-11-01',
            '23:30',
            '2026-11-02',
            '00:30',
            timezone: 'Europe/Lisbon',
        )->columns();
        self::assertSame('2026-11-02 00:30:00.000000', $time['local_end']);
        $this->expectException(InvalidArgumentException::class);
        FixedTimeDefinition::fromCivilInput('2026-11-01', '23:30', endTime: '00:30', timezone: 'UTC');
    }

    public function testFoldChoiceCanDescribeElapsedIntervalWithRepeatedCivilClock(): void
    {
        $time = FixedTimeDefinition::fromCivilInput(
            '2026-10-25',
            '02:30',
            endTime: '02:30',
            timezone: 'Europe/Berlin',
            startFold: FoldPolicy::Earlier,
            endFold: FoldPolicy::Later,
            durationMode: 'elapsed',
        )->columns();
        self::assertSame('2026-10-25 00:30:00.000000', $time['start_utc']);
        self::assertSame('2026-10-25 01:30:00.000000', $time['end_utc']);
    }

    /** @param array<int|string, mixed> $input */
    #[DataProvider('invalidInput')]
    public function testInvalidOrConflictingInputsAreNeverSilentlyNormalized(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        FixedTimeDefinition::fromCivilInput(...$input);
    }
}

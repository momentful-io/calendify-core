<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Publishing;

use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Extension\Contract\Type\ContextTimeInput;
use Calendify\Core\Module\Publishing\Http\Resource\TimeInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiTimeInputTest extends TestCase
{
    /** @return iterable<string, array{TimeInput}> */
    public static function invalidShapes(): iterable
    {
        yield 'fixed with relative offset' => [new TimeInput('date', startDate: '2026-11-01', offsetDays: 0)];
        yield 'relative missing day' => [new TimeInput('relative', relativeShape: 'date', durationDays: 1)];
        yield 'relative with absolute zone' => [
            new TimeInput(
                'relative',
                timezone: 'UTC',
                offsetDays: 0,
                relativeShape: 'date',
                durationDays: 1,
            ),
        ];
        yield 'relative date with clock' => [
            new TimeInput(
                'relative',
                offsetDays: 0,
                relativeShape: 'date',
                clock: '12:00:00',
                durationDays: 1,
            ),
        ];
        yield 'relative clock without clock' => [new TimeInput('relative', offsetDays: 0, relativeShape: 'zoned')];
        yield 'relative clock with day duration' => [
            new TimeInput(
                'relative',
                offsetDays: 0,
                relativeShape: 'zoned',
                clock: '12:00:00',
                durationDays: 1,
            ),
        ];
        yield 'negative relative day' => [
            new TimeInput(
                'relative',
                offsetDays: -1,
                relativeShape: 'date',
                durationDays: 1,
            ),
        ];
        yield 'unsupported shape' => [new TimeInput('recurrence')];
        yield 'missing date' => [new TimeInput('date')];
        yield 'date with timezone' => [new TimeInput('date', startDate: '2026-11-01', timezone: 'UTC')];
        yield 'date with fold' => [new TimeInput('date', startDate: '2026-11-01', startFold: 'later')];
        yield 'date with elapsed' => [new TimeInput('date', startDate: '2026-11-01', durationMode: 'elapsed')];
        yield 'zoned with date' => [
            new TimeInput(
                'zoned',
                startDate: '2026-11-01',
                localStart: '2026-11-01T10:00:00',
                timezone: 'UTC',
            ),
        ];
        yield 'unknown fold policy' => [
            new TimeInput(
                'zoned',
                localStart: '2026-11-01T10:00:00',
                timezone: 'UTC',
                startFold: 'guess',
            ),
        ];
    }

    public function testRelativeInputRetainsProgrammeDayClockAndDurationPolicies(): void
    {
        $date = (new TimeInput('relative', offsetDays: 0, relativeShape: 'date', durationDays: 1))->definition();
        self::assertInstanceOf(RelativeTimeDefinition::class, $date);
        self::assertSame('0', $date->columns()['offset_days']);
        $clock = (new TimeInput(
            'relative',
            startFold: 'earlier',
            durationMode: 'elapsed',
            offsetDays: 2,
            relativeShape: 'zoned',
            clock: '23:30:00',
            durationSeconds: 7200,
            gapPolicy: 'skip',
        ))->definition();
        self::assertInstanceOf(RelativeTimeDefinition::class, $clock);
        $columns = $clock->columns();
        self::assertSame(['relative', '2', '7200', 'elapsed', 'earlier', 'skip'],
            [
                $columns['shape'],
                $columns['offset_days'],
                $columns['duration_seconds'],
                $columns['duration_mode'],
                $columns['fold_policy'],
                $columns['gap_policy'],
            ]);
    }

    public function testDateAndUnknownTimeStayDistinctAndDoNotInventTimezoneOrAnUnknownEnd(): void
    {
        $dateInput = (new TimeInput('date', startDate: '2026-11-01'))->definition();
        $unknownInput = (new TimeInput('unknown', startDate: '2026-11-01'))->definition();
        self::assertInstanceOf(FixedTimeDefinition::class, $dateInput);
        self::assertInstanceOf(FixedTimeDefinition::class, $unknownInput);
        $date = $dateInput->columns();
        $unknown = $unknownInput->columns();
        self::assertSame(['date', '2026-11-01', '2026-11-02'], [$date['shape'], $date['start_date'], $date['end_date']],
        );
        self::assertSame(['unknown', '2026-11-01', null],
            [$unknown['shape'], $unknown['start_date'], $unknown['end_date']]);
        self::assertArrayNotHasKey('timezone', $date);
    }

    public function testBothFoldChoicesAndElapsedDurationReachTheCoreResolver(): void
    {
        $value = (new TimeInput(
            'zoned', localStart: '2026-10-25T02:30:00.123456', localEnd: '2026-10-25T02:30:00.123456',
            timezone: 'Europe/Berlin', startFold: 'earlier', endFold: 'later', durationMode: 'elapsed',
        ))->definition();
        self::assertInstanceOf(FixedTimeDefinition::class, $value);
        $value = $value->columns();
        self::assertSame('2026-10-25 00:30:00.123456', $value['start_utc']);
        self::assertSame('2026-10-25 01:30:00.123456', $value['end_utc']);
        self::assertSame('elapsed', $value['duration_mode']);
    }

    public function testUnzonedExplicitInputWaitsForTheContextAndPreservesFoldPolicies(): void
    {
        $input = (new TimeInput(
            'zoned', localStart: '2026-10-25T02:30:00.123456', localEnd: '2026-10-25T02:30:00.123456',
            startFold: 'earlier', endFold: 'later', durationMode: 'elapsed',
        ))->definition();
        self::assertInstanceOf(ContextTimeInput::class, $input);
        $columns = $input->resolve('Europe/Berlin')->columns();
        self::assertSame('2026-10-25 00:30:00.123456', $columns['start_utc']);
        self::assertSame('2026-10-25 01:30:00.123456', $columns['end_utc']);
        self::assertSame('elapsed', $columns['duration_mode']);
        $this->expectExceptionMessage('time.gap');
        (new ContextTimeInput('2026-03-29T02:30:00', '2026-03-29T03:30:00'))->resolve('Europe/Berlin');
    }

    public function testSimpleRecurrenceUsesTheSameAbsoluteValueAndAuthoredInclusiveEndDate(): void
    {
        $api = (new TimeInput(
            'zoned',
            localStart: '2026-03-28T10:00:00.123456',
            localEnd: '2026-03-28T11:00:00.654321',
            timezone: 'Europe/Berlin',
            gapPolicy: 'skip',
            rrule: 'FREQ=DAILY;UNTIL=20260330T215959Z',
        ))->definition();
        self::assertInstanceOf(FixedTimeDefinition::class, $api);
        $native = FixedTimeDefinition::zoned(
            '2026-03-28T10:00:00.123456',
            '2026-03-28T11:00:00.654321',
            'Europe/Berlin',
        )->repeating('DAILY', endDate: '2026-03-30');
        self::assertSame($native->columns(), $api->columns());
        self::assertSame('calendify.recurrence', $api->provider());
        self::assertSame('FREQ=DAILY;INTERVAL=1;UNTIL=20260330T215959Z', $api->recurrence?->value());
        self::assertSame(
            'FREQ=YEARLY;INTERVAL=1;UNTIL=20281231',
            FixedTimeDefinition::date('2026-11-01')->repeating('YEARLY', endDate: '2028-12-31')->recurrence?->value(),
        );
        $this->expectExceptionMessage('time.recurrence_requires_absolute_input');
        (new TimeInput(
            'relative', offsetDays: 0, relativeShape: 'date', durationDays: 1, rrule: 'FREQ=DAILY',
        ))->definition();
    }

    #[DataProvider('invalidShapes')]
    public function testMixedMissingOrIrrelevantAuthoringFieldsAreRefused(TimeInput $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        $input->definition();
    }
}

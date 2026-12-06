<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\RelativeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Personal\ProgrammeProgress;
use Calendify\Core\Shared\Json\PayloadValidator;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RelativeTimeDefinitionTest extends TestCase
{
    /** @return iterable<string, array{string,string,int,string,FoldPolicy,string}> */
    public static function durations(): iterable
    {
        yield 'spring wall' => [
            '2026-03-29',
            '01:30:00',
            7200,
            'wall',
            FoldPolicy::Later,
            '2026-03-29 01:30:00.000000',
        ];
        yield 'spring elapsed' => [
            '2026-03-29',
            '01:30:00',
            7200,
            'elapsed',
            FoldPolicy::Later,
            '2026-03-29 02:30:00.000000',
        ];
        yield 'autumn wall late end' => [
            '2026-10-25',
            '00:30:00',
            7200,
            'wall',
            FoldPolicy::Later,
            '2026-10-25 01:30:00.000000',
        ];
        yield 'autumn wall early end' => [
            '2026-10-25',
            '00:30:00',
            7200,
            'wall',
            FoldPolicy::Earlier,
            '2026-10-25 00:30:00.000000',
        ];
        yield 'autumn elapsed' => [
            '2026-10-25',
            '00:30:00',
            7200,
            'elapsed',
            FoldPolicy::Later,
            '2026-10-25 00:30:00.000000',
        ];
    }

    /** @return iterable<string, array{string,string,string}> */
    public static function gaps(): iterable
    {
        yield 'spring' => ['2026-03-29', '02:30:00', 'Europe/Berlin'];
        yield 'date line' => ['2011-12-30', '12:00:00', 'Pacific/Apia'];
        yield 'midnight' => ['2018-11-04', '00:30:00', 'America/Sao_Paulo'];
    }

    /** @return iterable<string, array{string}> */
    public static function ranges(): iterable
    {
        foreach (
            [
                'date overflow',
                'utc overflow',
                'negative day',
                'null all day end',
                'zero duration',
                'bad clock',
                'excess precision',
                'bad mode',
                'bad timezone',
            ] as $case
        ) {
            yield $case => [$case];
        }
    }

    public function testProgrammeCalendarDayUsesCivilZoneAcrossDstAndSkippedDate(): void
    {
        $progress = ProgrammeProgress::class;
        self::assertSame([2, 3, '2026-03-31'],
            $progress::fields('2026-03-29', 'Europe/Berlin', new DateTimeImmutable('2026-03-30T00:15:00Z'), 3));
        self::assertSame([2, null, null],
            $progress::fields('2011-12-30', 'Pacific/Apia', new DateTimeImmutable('2011-12-30T12:00:00Z'), null));
        self::assertSame([0, 0, null],
            $progress::fields('2026-11-01', 'UTC', new DateTimeImmutable('2026-10-31T23:59:59Z'), 0));
        self::assertSame([1, null, null],
            $progress::fields('2026-11-01', 'UTC', new DateTimeImmutable('2026-11-01T00:00:00Z'), null));
    }

    public function testProductionProviderPreservesDateUnknownAndWallElapsedRunSemantics(): void
    {
        $provider = new RelativeRuleProvider();
        $payloads = new PayloadValidator($provider->schemas());
        $anchor = new RuleAnchor(
            Identity::create(), Identity::create(), CivilDate::fromString('2026-03-29'),
            'Europe/Berlin', PlacementPath::fromString((string) Identity::create()), 0, 0,
        );
        self::assertTrue($provider->supportsRelativeUnitReading());
        foreach (
            [
                'date' => RelativeTimeDefinition::date(1),
                'unknown' => RelativeTimeDefinition::date(1, null, true),
            ] as $shape => $definition
        ) {
            $payloads->validate($definition->parameters(), 'urn:calendify:payload:time-relative:1');
            $time = $provider->prepare($this->rule($definition))->original($anchor, 'unit');
            self::assertSame('2026-03-30', $time?->startDate);
            self::assertSame($shape, $time->shape);
            self::assertSame('date' === $shape ? '2026-03-31' : null, $time->endDate);
        }
        foreach (['wall' => '2026-03-29 01:30:00.000000', 'elapsed' => '2026-03-29 02:30:00.000000'] as $mode => $end) {
            $definition = RelativeTimeDefinition::zoned(0, '01:30:00', 7200, $mode);
            $payloads->validate($definition->parameters(), 'urn:calendify:payload:time-relative:1');
            $time = $provider->prepare($this->rule($definition))->original($anchor, 'unit');
            self::assertSame('2026-03-29 00:30:00.000000', $time?->startUtc);
            self::assertSame($end, $time->endUtc);
        }
    }

    /** @param array<string,string|null> $changes */
    private function rule(RelativeTimeDefinition $definition, array $changes = []): RuleInput
    {
        $fields = [
            'version' => '1',
            'calendar_key' => 'gregorian',
            'variant_key' => 'default',
            'rrule' => null,
            'timezone' => null,
            'start_date' => null,
            'end_date' => null,
            'local_start' => null,
            'local_end' => null,
            'start_utc' => null,
            'end_utc' => null,
        ];

        return new RuleInput(
            Identity::create(),
            Identity::create(),
            'calendify.relative',
            array_replace($fields, $definition->columns(), $changes),
            $definition->parameters(),
        );
    }

    public function testProductionProviderRefusesFuturePayloadAndMalformedOrCompetingBounds(): void
    {
        $provider = new RelativeRuleProvider();
        $rule = $this->rule(RelativeTimeDefinition::date(0));
        $invalid = [
            new RuleInput(
                $rule->content,
                $rule->series,
                $rule->provider,
                $rule->fields,
                str_replace('time-relative:1', 'time-relative:2', $rule->parameters),
            ),
            $this->rule(RelativeTimeDefinition::date(0), ['offset_days' => '0garbage']),
            $this->rule(RelativeTimeDefinition::date(0), ['start_date' => '2026-03-29']),
        ];
        foreach ($invalid as $candidate) {
            try {
                $provider->prepare($candidate);
                self::fail('Unsupported relative definition executed.');
            } catch (DomainException $failure) {
                self::assertSame('time.unsupported_relative_definition', $failure->getMessage());
            }
        }
    }

    public function testCivilDateTruthSurvivesASkippedZonedDateAndUnknownTimeStaysDistinct(): void
    {
        $anchor = CivilDate::fromString('2011-12-29');
        foreach (['UTC', 'Pacific/Apia', 'Europe/Berlin'] as $zone) {
            $date = RelativeTimeDefinition::date(1)->resolve($anchor, $zone, 0, 0);
            self::assertSame(
                [
                    'shape' => 'date',
                    'start_date' => '2011-12-30',
                    'end_date' => '2011-12-31',
                    'start_utc' => null,
                    'end_utc' => null,
                ],
                $date?->columns(),
            );
            $point = RelativeTimeDefinition::date(1, null, true)->resolve($anchor, $zone, 0, 0);
            self::assertSame('unknown', $point?->shape);
            self::assertSame('2011-12-30', $point->startDate);
            self::assertNull($point->endDate);
        }
    }

    public function testCalendarDaysPrecedeElapsedPlacementSecondsAcrossSpringGap(): void
    {
        $time = RelativeTimeDefinition::zoned(1, '01:30:00.123456', 7200)->resolve(
            CivilDate::fromString('2026-03-28'),
            'Europe/Berlin',
            0,
            3600,
        );
        self::assertSame('2026-03-29 01:30:00.123456', $time?->startUtc);
        self::assertSame('2026-03-29 03:30:00.123456', $time->endUtc);
    }

    #[DataProvider('durations')]
    public function testWallAndElapsedDurationsHaveExplicitTransitionPolicy(
        string $anchor,
        string $clock,
        int $duration,
        string $mode,
        FoldPolicy $endFold,
        string $end,
    ): void {
        $time = RelativeTimeDefinition::zoned(0, $clock, $duration, $mode, endFold: $endFold)->resolve(
            CivilDate::fromString($anchor),
            'Europe/Berlin',
            0,
            0,
        );
        self::assertSame($end, $time?->endUtc);
    }

    public function testHalfHourFoldAndMicrosecondsResolveBothOriginalInstants(): void
    {
        $date = CivilDate::fromString('2026-04-05');
        foreach (
            [
                [FoldPolicy::Earlier, '2026-04-04 14:45:00.100000'],
                [FoldPolicy::Later, '2026-04-04 15:15:00.100000'],
            ] as [$policy, $expected]
        ) {
            self::assertSame(
                $expected,
                RelativeTimeDefinition::zoned(0, '01:45:00.1', fold: $policy)->resolve(
                    $date,
                    'Australia/Lord_Howe',
                    0,
                    0,
                )?->startUtc,
            );
        }
        $this->expectExceptionMessage('time.ambiguous');
        RelativeTimeDefinition::zoned(0, '01:45:00', gap: 'skip')->resolve($date, 'Australia/Lord_Howe', 0, 0);
    }

    #[DataProvider('gaps')]
    public function testAuthoredGapSkipsOnlyWhenExplicitlyRequested(string $date, string $clock, string $zone): void
    {
        self::assertNull(
            RelativeTimeDefinition::zoned(0, $clock, gap: 'skip')->resolve(CivilDate::fromString($date), $zone, 0, 0),
        );
        $this->expectExceptionMessage('time.gap');
        RelativeTimeDefinition::zoned(0, $clock)->resolve(CivilDate::fromString($date), $zone, 0, 0);
    }

    public function testWallEndInsideGapIsAlsoRejectedOrSkipped(): void
    {
        self::assertNull(
            RelativeTimeDefinition::zoned(0, '01:30:00', 3600, gap: 'skip')->resolve(
                CivilDate::fromString('2026-03-29'),
                'Europe/Berlin',
                0,
                0,
            ),
        );
        $this->expectExceptionMessage('time.gap');
        RelativeTimeDefinition::zoned(0, '01:30:00', 3600)->resolve(
            CivilDate::fromString('2026-03-29'),
            'Europe/Berlin',
            0,
            0,
        );
    }

    public function testDateSecondsAreExplicitlyUnsupported(): void
    {
        $this->expectExceptionMessage('time.date_seconds_unsupported');
        RelativeTimeDefinition::date(0)->resolve(CivilDate::fromString('2026-03-29'), 'UTC', 0, 1);
    }

    #[DataProvider('ranges')]
    public function testSqlRangeAndInvalidInputsFailExplicitly(string $case): void
    {
        $this->expectException(InvalidArgumentException::class);
        match ($case) {
            'date overflow' => RelativeTimeDefinition::date(1)->resolve(
                CivilDate::fromString('9999-12-31'),
                'UTC',
                0,
                0,
            ),
            'utc overflow' => RelativeTimeDefinition::zoned(0, '23:59:59', 2, 'elapsed')->resolve(
                CivilDate::fromString('9999-12-31'),
                'UTC',
                0,
                0,
            ),
            'negative day' => RelativeTimeDefinition::date(-1),
            'null all day end' => RelativeTimeDefinition::date(0, null),
            'zero duration' => RelativeTimeDefinition::zoned(0, '12:00:00', 0),
            'bad clock' => RelativeTimeDefinition::zoned(0, '24:00:00'),
            'excess precision' => RelativeTimeDefinition::zoned(0, '12:00:00.1234567'),
            'bad mode' => RelativeTimeDefinition::zoned(0, '12:00:00', durationMode: 'invented'),
            default => RelativeTimeDefinition::zoned(0, '12:00:00')->resolve(
                CivilDate::fromString('2026-03-29'),
                '+02:00',
                0,
                0,
            ),
        };
    }
}

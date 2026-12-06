<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Definition\RecurrenceRule;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Version;

final class RecurrenceRuleTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function unsupported(): iterable
    {
        foreach (
            [
                'FREQ=HOURLY',
                'FREQ=DAILY;BYDAY=MO',
                'FREQ=DAILY;COUNT=2;UNTIL=20261231',
                'FREQ=DAILY;INTERVAL=0',
                'FREQ=DAILY;FREQ=WEEKLY',
                'FREQ=MONTHLY;COUNT=1000001',
                'FREQ=DAILY;UNTIL=20260230',
                'FREQ=DAILY;UNTIL=20260329T250000Z',
                'FREQ=DAILY;INTERVAL=367',
                'freq=daily',
            ] as $value
        ) {
            yield [$value];
        }
    }

    public function testMonthlyMissingDatesAndLeapYearsUseRfcDatesRatherThanPhpOverflow(): void
    {
        $slots = $this->read(
            $this->input(FixedTimeDefinition::date('2026-01-31'), 'FREQ=MONTHLY;COUNT=3'),
            '2026-01-01',
            '2026-06-01',
        );
        self::assertSame(['2026-01-31', '2026-03-31', '2026-05-31'],
            array_map(static fn($slot) => $slot->time->startDate, $slots));
        $provider = new RecurrenceRuleProvider();
        $leap = $this->input(FixedTimeDefinition::date('2024-02-29'), 'FREQ=YEARLY;COUNT=3');
        self::assertSame('2032-02-29', $provider->original($leap, 'date:2032-02-29')?->startDate);
        self::assertNull($provider->original($leap, 'date:2036-02-29'));
        self::assertNull($provider->original($leap, 'date:2025-03-01'));
    }

    /** @return list<OccurrenceSlot> */
    private function read(RuleInput $rule, string $from, string $until): array
    {
        return iterator_to_array(
            (new RecurrenceRuleProvider())->evaluate($rule, $this->window($from, $until))->slots,
            false,
        );
    }

    private function window(string $from, string $until): ReadWindow
    {
        return new ReadWindow(
            CivilDate::fromString($from),
            CivilDate::fromString($until),
            new DateTimeImmutable($from . 'T00:00:00Z'),
            new DateTimeImmutable($until . 'T00:00:00Z'),
        );
    }

    private function input(FixedTimeDefinition $base, string $rrule, string $gap = 'reject'): RuleInput
    {
        return new RuleInput(
            Identity::create(), Identity::create(), 'calendify.recurrence', array_replace(
                $base->columns() + [
                    'calendar_key' => 'gregorian',
                    'variant_key' => 'default',
                    'offset_days' => null,
                    'duration_seconds' => null,
                ],
                ['rrule' => $rrule, 'gap_policy' => $gap],
            ), '{"schema":"urn:calendify:payload:time-recurrence:1","data":{}}',
        );
    }

    public function testDateAndUnknownIntervalsRetainShapeAndOverlapsBeforeWindowStart(): void
    {
        foreach ([false, true] as $unknown) {
            $rule = $this->input(
                FixedTimeDefinition::date('2026-10-01', '2026-10-05', $unknown),
                'FREQ=WEEKLY;INTERVAL=2;UNTIL=20261029',
            );
            $slots = $this->read($rule, '2026-10-03', '2026-11-01');
            self::assertSame(['2026-10-01', '2026-10-15', '2026-10-29'],
                array_map(static fn($slot) => $slot->time->startDate, $slots));
            self::assertSame($unknown ? 'unknown' : 'date', $slots[0]->time->shape);
            self::assertSame('2026-10-05', $slots[0]->time->endDate);
            self::assertNull($slots[0]->time->startUtc);
        }
        $unknown = $this->read(
            $this->input(FixedTimeDefinition::date('2026-10-01', unknownTime: true), 'FREQ=DAILY;COUNT=2'),
            '2026-10-02',
            '2026-10-03',
        );
        self::assertCount(1, $unknown);
        self::assertNull($unknown[0]->time->endDate);
    }

    public function testZonedWallClocksAndFractionalSecondsSurviveDstAndRepeatedEvaluation(): void
    {
        $rule = $this->input(
            FixedTimeDefinition::zoned('2026-03-28T10:00:00.123456', '2026-03-28T11:00:00.654321', 'Europe/Berlin'),
            'FREQ=DAILY;COUNT=3',
        );
        $first = $this->read($rule, '2026-03-28', '2026-04-01');
        self::assertSame(['2026-03-28 09:00:00.123456', '2026-03-29 08:00:00.123456', '2026-03-30 08:00:00.123456'],
            array_map(static fn($slot) => $slot->time->startUtc, $first));
        self::assertSame('2026-03-29 09:00:00.654321', $first[1]->time->endUtc);
        self::assertEquals($first, $this->read($rule, '2026-03-28', '2026-04-01'));
        self::assertSame('unit', $first[0]->originalKey);
        self::assertSame('local:2026-03-29T10:00:00.123456', $first[1]->originalKey);
    }

    public function testSkippedGapsDoNotConsumeCountAndRejectNeverSilentlyNormalizes(): void
    {
        $base = FixedTimeDefinition::zoned('2026-03-28T02:30:00', '2026-03-28T03:30:00', 'Europe/Berlin');
        $rule = $this->input($base, 'FREQ=DAILY;COUNT=3', 'skip');
        $slots = $this->read($rule, '2026-03-28', '2026-04-02');
        self::assertSame(['2026-03-28 01:30:00.000000', '2026-03-30 00:30:00.000000', '2026-03-31 00:30:00.000000'],
            array_map(static fn($slot) => $slot->time->startUtc, $slots));
        self::assertNull((new RecurrenceRuleProvider())->original($rule, 'local:2026-03-29T02:30:00.000000'));
        $this->expectExceptionMessage('time.gap');
        $this->read($this->input($base, 'FREQ=DAILY;COUNT=3', 'reject'), '2026-03-28', '2026-04-02');
    }

    public function testFoldChoicesAndElapsedVersusWallEndsRemainExplicit(): void
    {
        $starts = [];
        foreach ([FoldPolicy::Earlier, FoldPolicy::Later] as $fold) {
            $rule = $this->input(
                FixedTimeDefinition::zoned('2026-10-24T02:30:00', '2026-10-24T03:30:00', 'Europe/Berlin', $fold),
                'FREQ=DAILY;COUNT=2',
            );
            $starts[] = $this->read($rule, '2026-10-24', '2026-10-27')[1]->time->startUtc;
        }
        self::assertSame(['2026-10-25 00:30:00.000000', '2026-10-25 01:30:00.000000'], $starts);
        $ends = [];
        foreach (['wall', 'elapsed'] as $mode) {
            $rule = $this->input(
                FixedTimeDefinition::zoned(
                    '2026-03-28T01:30:00',
                    '2026-03-28T03:30:00',
                    'Europe/Berlin',
                    durationMode: $mode,
                ),
                'FREQ=DAILY;COUNT=2',
            );
            $ends[] = $this->read($rule, '2026-03-28', '2026-04-01')[1]->time->endUtc;
        }
        self::assertSame(['2026-03-29 01:30:00.000000', '2026-03-29 02:30:00.000000'], $ends);
        $this->expectExceptionMessage('time.ambiguous');
        $this->read(
            $this->input(
                FixedTimeDefinition::zoned('2026-10-24T02:30:00', null, 'Europe/Berlin'),
                'FREQ=DAILY;COUNT=2',
            ),
            '2026-10-24',
            '2026-10-27',
        );
    }

    public function testGapAfterWindowOrRuleEndCannotInvalidateAnEarlierCompletePage(): void
    {
        $base = FixedTimeDefinition::zoned('2026-03-28T02:30:00', '2026-03-28T03:30:00', 'Europe/Berlin');
        self::assertCount(1, $this->read($this->input($base, 'FREQ=DAILY'), '2026-03-28', '2026-03-29'));
        self::assertCount(
            1,
            $this->read($this->input($base, 'FREQ=DAILY;UNTIL=20260328T235959Z'), '2026-03-28', '2026-04-02'),
        );
    }

    public function testUtcUntilIsInclusiveAndDoesNotBecomeTheFloatingLibraryZone(): void
    {
        $rule = $this->input(
            FixedTimeDefinition::zoned('2026-03-28T10:00:00.123456', null, 'Europe/Berlin'),
            'FREQ=DAILY;UNTIL=20260329T080000Z',
        );
        self::assertCount(2, $this->read($rule, '2026-03-28', '2026-04-01'));
        $this->expectExceptionMessage('time.invalid_recurrence_until_shape');
        $this->read(
            $this->input(FixedTimeDefinition::date('2026-03-28'), 'FREQ=DAILY;UNTIL=20260329T080000Z'),
            '2026-03-28',
            '2026-04-01',
        );
    }

    public function testSharedEvaluatorResolvesMovedInOriginalOutsideWindowAndRetainsItsKey(): void
    {
        $rule = $this->input(FixedTimeDefinition::date('2026-01-01'), 'FREQ=DAILY;COUNT=2');
        $registry = new RuleRegistry([new RecurrenceRuleProvider()]);
        $evaluator = new SeriesEvaluator($registry);
        $prepared = $evaluator->prepare($rule);
        $window = $this->window('2026-11-01', '2026-11-02');
        $exception = new OccurrenceException(
            'date:2026-01-02', 'move', OccurrenceTime::date('2026-11-01', '2026-11-02'),
        );
        $slots = $evaluator->evaluatePrepared($prepared, null, [$exception], $window);
        self::assertCount(1, $slots);
        self::assertSame('date:2026-01-02', $slots[0]->originalKey);
        self::assertSame('2026-11-01', $slots[0]->time->startDate);
        self::assertSame([],
            $evaluator->evaluatePrepared(
                $prepared,
                null,
                [new OccurrenceException('unit', 'exclude', null)],
                $this->window('2026-01-01', '2026-01-02'),
            ));
        self::assertContains(Version::VERSION, $registry->inputs($rule)[7]);
    }

    public function testInfiniteRulesAreFinitePerRequestedWindow(): void
    {
        $rule = $this->input(FixedTimeDefinition::date('2000-01-01'), 'FREQ=DAILY');
        self::assertCount(2, $this->read($rule, '2000-01-01', '2000-01-03'));
    }

    #[DataProvider('unsupported')]
    public function testUnsupportedOrAmbiguousGrammarIsRefused(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        RecurrenceRule::fromString($value);
    }
}

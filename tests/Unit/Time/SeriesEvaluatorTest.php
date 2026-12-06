<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Time;

use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\SearchableTimeRule;
use Calendify\Core\Module\Time\OccurrenceExceptions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Time\ViewerOrder;
use Calendify\Core\Tests\Fixtures\Time\ControlledTimeProvider;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Generator;
use PHPUnit\Framework\TestCase;

final class SeriesEvaluatorTest extends TestCase
{
    public function testCompleteFiniteUnitsUseTheSameMoveExcludeAndIncludePolicyWithoutWindowClamp(): void
    {
        $policy = new OccurrenceExceptions();
        $base = ['unit' => new OccurrenceSlot('unit', OccurrenceTime::date('2026-11-01', '2026-11-02'))];
        $moved = $policy->apply(
            [new OccurrenceException('unit', 'move', OccurrenceTime::date('2060-04-01', '2060-04-02'))],
            $base,
            null,
            static fn(string $key): bool => 'unit' === $key,
        );
        self::assertSame('2060-04-01', $moved['unit']->time->startDate);
        self::assertSame([],
            $policy->apply([new OccurrenceException('unit', 'exclude', null)],
                $base,
                null,
                static fn(string $key): bool => 'unit' === $key));
        $added = $policy->apply(
            [new OccurrenceException('extra', 'include', OccurrenceTime::date('2060-04-03', '2060-04-04'))],
            $base,
            null,
            static fn(string $key): bool => 'unit' === $key,
        );
        self::assertSame(['unit', 'extra'], array_keys($added));
    }

    public function testMovedInOriginalOutsideWindowKeepsItsKeyAndCanBeExcluded(): void
    {
        $evaluator = new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]));
        $rule = $this->rule();
        $window = new ReadWindow(
            CivilDate::fromString('2027-02-01'), CivilDate::fromString('2027-02-02'),
            new DateTimeImmutable('2027-02-01T00:00:00Z'), new DateTimeImmutable('2027-02-02T00:00:00Z'),
        );
        $moved = new OccurrenceException('unit', 'move', OccurrenceTime::date('2027-02-01', '2027-02-02'));
        $slots = $evaluator->evaluate($rule, [$moved], $window);
        self::assertCount(1, $slots);
        self::assertSame('unit', $slots[0]->originalKey);
        self::assertSame('2027-02-01', $slots[0]->time->startDate);
        self::assertSame([], $evaluator->evaluate($rule, [new OccurrenceException('unit', 'exclude', null)], $window));
    }

    private function rule(): RuleInput
    {
        $fields = FixedTimeDefinition::date('2026-11-01')->columns() + [
            'version' => '1',
            'calendar_key' => 'gregorian',
            'variant_key' => 'default',
            'rrule' => null,
            'offset_days' => null,
        ];

        return new RuleInput(
            Identity::create(),
            Identity::create(),
            'calendify.fixed',
            $fields,
            '{"schema":"urn:calendify:payload:time-fixed:1","data":{}}',
        );
    }

    public function testDatabaseJsonFormattingAndTextOnlyReplacementDoNotChangeTemporalFingerprint(): void
    {
        $evaluator = new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]));
        $rule = $this->rule();
        $reformatted = new RuleInput(
            $rule->content,
            $rule->series,
            $rule->provider,
            $rule->fields,
            '{"data": {}, "schema": "urn:calendify:payload:time-fixed:1"}',
        );
        $before = $evaluator->fingerprint($rule, [], 'invented-tzdata');
        self::assertSame(
            $before,
            $evaluator->fingerprint($reformatted, [new OccurrenceException('unit', 'replace', null)], 'invented-tzdata'),
        );
        self::assertNotSame($before, $evaluator->fingerprint($rule, [], 'invented-next-tzdata'));
        self::assertNotSame(
            $before,
            $evaluator->fingerprint($rule, [new OccurrenceException('unit', 'exclude', null)], 'invented-tzdata'),
        );
    }

    public function testDuplicateProviderKeysAreRejected(): void
    {
        $this->expectExceptionMessage('time.duplicate_provider');
        new RuleRegistry([new FixedRuleProvider(), new FixedRuleProvider()]);
    }

    public function testProviderVersionAndSchemaSelectorIndependentlyInvalidateTemporalOutput(): void
    {
        $rule = $this->rule();
        $baseline = (new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()])))->fingerprint(
            $rule,
            [],
            'invented-time-data',
        );
        $nextProvider = new SeriesEvaluator(new RuleRegistry([new ControlledTimeProvider(version: '2')]));
        self::assertNotSame($baseline, $nextProvider->fingerprint($rule, [], 'invented-time-data'));
        $selector = 'urn:invented:time-fixed:2';
        $nextSchema = new SeriesEvaluator(new RuleRegistry([new ControlledTimeProvider(payloadSchema: $selector)]));
        $nextRule = new RuleInput(
            $rule->content,
            $rule->series,
            $rule->provider,
            $rule->fields,
            str_replace('urn:calendify:payload:time-fixed:1', $selector, $rule->parameters),
        );
        self::assertNotSame($baseline, $nextSchema->fingerprint($nextRule, [], 'invented-time-data'));
    }

    public function testUnknownProviderIsNotSuccessfulEmpty(): void
    {
        $registry = new RuleRegistry([]);
        $this->expectExceptionMessage('time.provider_unavailable');
        $registry->require('invented.absent');
    }

    public function testExistenceSearchFindsSparseRecurrencesBeyondAnyYearWindowAndProvesFiniteExhaustion(): void
    {
        $time = FixedTimeDefinition::date('2026-01-01')->repeating('YEARLY', 366, 2);
        $rule = $this->timeRule($time);
        $evaluator = new SeriesEvaluator(new RuleRegistry([new RecurrenceRuleProvider()]));
        self::assertTrue(
            $evaluator->anyBefore(
                $rule,
                [],
                null,
                null,
                static fn(OccurrenceTime $slot): bool => $slot->startDate >= '2200-01-01',
            ),
        );
        self::assertFalse(
            $evaluator->anyBefore(
                $rule,
                [],
                null,
                null,
                static fn(OccurrenceTime $slot): bool => $slot->startDate >= '2393-01-01',
            ),
        );
        self::assertFalse(
            $evaluator->anyBefore(
                $rule,
                [],
                CivilDate::fromString('2026-01-01'),
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
                static fn(): bool => true,
            ),
        );
    }

    private function timeRule(FixedTimeDefinition $time): RuleInput
    {
        $fields = $time->columns() + [
            'version' => '1',
            'calendar_key' => 'gregorian',
            'variant_key' => 'default',
            'rrule' => null,
            'offset_days' => null,
            'duration_seconds' => null,
            'local_start' => null,
            'local_end' => null,
            'timezone' => null,
            'start_date' => null,
            'end_date' => null,
            'start_utc' => null,
            'end_utc' => null,
        ];

        return new RuleInput(Identity::create(), Identity::create(), $time->provider(), $fields, $time->parameters());
    }

    public function testOpenSearchValidatesAndAppliesMovesIncludesAndExclusionsBeforeWitnesses(): void
    {
        $evaluator = new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]));
        $before = CivilDate::fromString('2026-01-01');
        $utc = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $moved = new OccurrenceException('unit', 'move', OccurrenceTime::date('2025-12-31', '2026-01-01'));
        self::assertTrue($evaluator->anyBefore($this->rule(), [$moved], $before, $utc, static fn(): bool => true));
        self::assertFalse(
            $evaluator->anyBefore(
                $this->rule(),
                [new OccurrenceException('unit', 'exclude', null)],
                null,
                null,
                static fn(): bool => true,
            ),
        );
        $future = new OccurrenceException('extra', 'include', OccurrenceTime::date('2028-01-01', '2028-01-02'));
        self::assertFalse($evaluator->anyBefore($this->rule(), [$future], $before, $utc, static fn(): bool => true));
        $this->expectExceptionMessage('evaluation.exception_original_missing');
        $evaluator->anyBefore(
            $this->rule(),
            [new OccurrenceException('absent', 'exclude', null)],
            null,
            null,
            static fn(): bool => true,
        );
    }

    public function testOpenSearchUsesExactUtcCutoffAndDoesNotCollapseDateTruthIntoViewerInstants(): void
    {
        $time = FixedTimeDefinition::zoned('2026-11-05T00:00:00', null, 'Europe/Berlin');
        $rule = $this->timeRule($time);
        $evaluator = new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]));
        self::assertFalse(
            $evaluator->anyBefore(
                $rule,
                [],
                CivilDate::fromString('2026-11-05'),
                new DateTimeImmutable('2026-11-04T23:00:00Z'),
                static fn(): bool => true,
            ),
        );
        self::assertTrue(
            $evaluator->anyBefore(
                $rule,
                [],
                CivilDate::fromString('2026-11-05'),
                new DateTimeImmutable('2026-11-04T23:00:00.000001Z'),
                static fn(): bool => true,
            ),
        );
        self::assertFalse(
            $evaluator->anyBefore(
                $this->rule(),
                [],
                CivilDate::fromString('2026-11-01'),
                new DateTimeImmutable('2026-11-02T00:00:00Z'),
                static fn(): bool => true,
            ),
        );
    }

    public function testOpenSearchStopsOnAProvenInfiniteRuleWitness(): void
    {
        $time = FixedTimeDefinition::date('2000-01-01')->repeating('DAILY');
        $rule = $this->timeRule($time);
        $evaluator = new SeriesEvaluator(new RuleRegistry([new RecurrenceRuleProvider()]));
        self::assertTrue($evaluator->anyBefore($rule, [], null, null, static fn(): bool => true));
    }

    public function testOldProvidersRemainValidForFiniteReadsAndExplicitlyRefuseUnsupportedOpenSearch(): void
    {
        $evaluator = new SeriesEvaluator(new RuleRegistry([new ControlledTimeProvider()]));
        $window = new ReadWindow(
            CivilDate::fromString('2026-11-01'), CivilDate::fromString('2026-11-02'),
            new DateTimeImmutable('2026-11-01T00:00:00Z'), new DateTimeImmutable('2026-11-02T00:00:00Z'),
        );
        self::assertCount(1, $evaluator->evaluate($this->rule(), [], $window));
        $this->expectExceptionMessage('time.search_capability_unavailable');
        $evaluator->anyBefore($this->rule(), [], null, null, static fn(): bool => true);
    }

    public function testOpenSearchCanReachTheLastSupportedCivilDateWithoutAChosenWindowLimit(): void
    {
        $time = FixedTimeDefinition::date('9998-12-31', unknownTime: true)->repeating('YEARLY', count: 2);
        $evaluator = new SeriesEvaluator(new RuleRegistry([new RecurrenceRuleProvider()]));
        self::assertTrue(
            $evaluator->anyBefore(
                $this->timeRule($time),
                [],
                null,
                null,
                static fn(OccurrenceTime $slot): bool => '9999-12-31' === $slot->startDate,
            ),
        );
    }

    public function testIncludedWitnessCannotBypassAnUnsupportedPlacementTransform(): void
    {
        $evaluator = new SeriesEvaluator(new RuleRegistry([new FixedRuleProvider()]));
        $anchor = new RuleAnchor(
            Identity::create(), Identity::create(), CivilDate::fromString('2026-11-01'), 'UTC',
            PlacementPath::fromString((string) Identity::create()), 1, 0,
        );
        $this->expectExceptionMessage('time.fixed_anchor_offset_unsupported');
        $evaluator->anyBefore(
            $this
                ->rule()->anchored($anchor),
            [new OccurrenceException('extra', 'include', OccurrenceTime::date('2026-11-05', '2026-11-06'))],
            null,
            null,
            static fn(): bool => true,
        );
    }

    public function testEarliestOrderedSearchAccountsForMovedFirstOccurrenceAndEarlierIncludesWithoutExpandingInfinity(
    ): void {
        $rule = $this->timeRule(FixedTimeDefinition::date('2000-01-01')->repeating('DAILY'));
        $evaluator = new SeriesEvaluator(new RuleRegistry([new RecurrenceRuleProvider()]));
        $order = new ViewerOrder(new DateTimeZone('UTC'));
        $moved = new OccurrenceException('unit', 'move', OccurrenceTime::date('2090-01-01', '2090-01-02'));
        $first = $evaluator->matchingBefore($rule, [$moved], null, null, static fn(): bool => true, $order);
        self::assertSame('2000-01-02', $first?->startDate);
        $included = new OccurrenceException('extra', 'include', OccurrenceTime::date('1999-12-31', '2000-01-01'));
        self::assertSame(
            '1999-12-31',
            $evaluator->matchingBefore(
                $rule,
                [$moved, $included],
                null,
                null,
                static fn(): bool => true,
                $order,
            )?->startDate,
        );
    }

    public function testUnorderedSearchProvidersAreExhaustedToProveAMinimum(): void
    {
        $plan = $this->createStub(SearchableTimeRule::class);
        $plan->method('originalsBefore')->willReturn([
            new OccurrenceSlot('late', OccurrenceTime::date('2026-11-10', '2026-11-11')),
            new OccurrenceSlot('early', OccurrenceTime::date('2026-11-01', '2026-11-02')),
        ]);
        $evaluator = $this->searchEvaluator($plan);
        $order = new ViewerOrder(new DateTimeZone('UTC'));
        self::assertSame(
            '2026-11-01',
            $evaluator->matchingBefore($this->rule(), [], null, null, static fn(): bool => true, $order)?->startDate,
        );
        self::assertSame(
            '2026-11-10',
            $evaluator->matchingBefore($this->rule(), [], null, null, static fn(): bool => true)?->startDate,
        );
    }

    private function searchEvaluator(SearchableTimeRule $plan): SeriesEvaluator
    {
        $provider = $this->createStub(PreparedTimeRuleProvider::class);
        $provider->method('describe')->willReturn((new FixedRuleProvider())->describe());
        $provider->method('schemas')->willReturn(iterator_to_array((new FixedRuleProvider())->schemas()));
        $provider->method('temporalInputs')->willReturn([]);
        $provider->method('prepare')->willReturn($plan);

        return new SeriesEvaluator(new RuleRegistry([$provider]));
    }

    public function testUnorderedPartialMinimumCannotBecomeSuccessfulOutput(): void
    {
        $plan = $this->createStub(SearchableTimeRule::class);
        $plan->method('originalsBefore')->willReturnCallback(static function (): Generator {
            yield new OccurrenceSlot('partial', OccurrenceTime::date('2026-11-10', '2026-11-11'));
            throw new DomainException('invented.partial_failure');
        });
        $order = new ViewerOrder(new DateTimeZone('UTC'));
        $this->expectExceptionMessage('invented.partial_failure');
        $this->searchEvaluator($plan)->matchingBefore($this->rule(), [], null, null, static fn(): bool => true, $order);
    }
}

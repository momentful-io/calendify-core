<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRulePlan;
use Calendify\Core\Extension\Contract\Time\ChronologicalTimeRule;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\SearchableTimeRule;
use Calendify\Core\Shared\Time\ViewerOrder;
use DateTimeImmutable;
use Generator;

/** Complete and validate pure evaluation before writing any output generation. Finite reads and existence proofs share exception policy.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SeriesEvaluator
{
    public function __construct(private RuleRegistry $providers) {}

    public function preparationIdentity(string $timeVersion): string
    {
        return $this->providers->preparationIdentity($timeVersion);
    }

    /** @param list<OccurrenceException> $exceptions */
    public function fingerprint(RuleInput $rule, array $exceptions, string $timeVersion): string
    {
        $temporal = array_filter(
            $exceptions,
            static fn(OccurrenceException $exception): bool => 'replace' !== $exception->action
                || null !== $exception->replacement,
        );
        $inputs = [
            $this->providers->inputs($rule),
            $timeVersion,
            array_values(
                array_map(static fn(OccurrenceException $exception): array => $exception->temporalInputs(), $temporal),
            ),
        ];
        $encoded = json_encode($inputs, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return hash('sha256', $encoded, true);
    }

    /** The same installed schema/provider validation, without an unused semantic hash. */
    public function validate(RuleInput $rule): void
    {
        $this->providers->validate($rule);
    }

    /** @return array<string,true> */
    public function relativeUnitReaders(): array
    {
        return $this->providers->relativeUnitReaders();
    }

    /** A caller may stop only by refusing output; successful completeness still requires finishing iteration.
     * @param list<OccurrenceException> $exceptions
     *
     * @return Generator<int,OccurrenceSlot>
     */
    public function iterate(RuleInput $rule, array $exceptions, ReadWindow $window): Generator
    {
        $provider = $this->providers->require($rule->provider);
        $evaluation = $provider->evaluate($rule, $window);
        yield from $this->stream(
            $evaluation,
            $exceptions,
            $window,
            static fn(string $key): bool => null !== $provider->original($rule, $key),
        );
    }

    /**
     * @param list<OccurrenceException> $exceptions
     *
     * @return list<OccurrenceSlot>
     */
    public function evaluate(RuleInput $rule, array $exceptions, ReadWindow $window): array
    {
        $provider = $this->providers->require($rule->provider);
        $evaluation = $provider->evaluate($rule, $window);
        $slots = $this->baseSlots($evaluation, $window);
        $slots = $this->applyExceptions($rule, $exceptions, $slots, $window);

        return array_values($slots);
    }

    /** @return array<string, OccurrenceSlot> */
    private function baseSlots(RuleEvaluation $evaluation, ReadWindow $window): array
    {
        $slots = [];
        foreach ($this->originalSlots($evaluation, $window) as $slot) {
            $slots[$slot->originalKey] = $slot;
        }

        return $slots;
    }

    /** @return Generator<int,OccurrenceSlot> */
    private function originalSlots(RuleEvaluation $evaluation, ReadWindow $window): Generator
    {
        $this->coverage($evaluation, $window);
        $seen = [];
        foreach ($evaluation->slots as $slot) {
            if (isset($seen[$slot->originalKey])) {
                throw new OperationFailed('evaluation.duplicate_original_key');
            }
            $seen[$slot->originalKey] = true;
            if (!$slot->time->overlaps($evaluation->coveredWindow)) {
                throw new OperationFailed('evaluation.provider_outside_coverage');
            }
            if ($slot->time->overlaps($window)) {
                yield $slot;
            }
        }
    }

    private function coverage(RuleEvaluation $evaluation, ReadWindow $window): void
    {
        if (!$evaluation->complete || !$evaluation->coveredWindow->contains($window)) {
            throw new OperationFailed('evaluation.incomplete_provider');
        }
    }

    /**
     * @param list<OccurrenceException> $exceptions
     * @param array<string, OccurrenceSlot> $slots
     *
     * @return array<string, OccurrenceSlot>
     */
    private function applyExceptions(RuleInput $rule, array $exceptions, array $slots, ReadWindow $window): array
    {
        $provider = $this->providers->require($rule->provider);

        return (new OccurrenceExceptions())->apply(
            $exceptions,
            $slots,
            $window,
            static fn(string $key): bool => null !== $provider->original($rule, $key),
        );
    }

    /** @param list<OccurrenceException> $exceptions
     * @param callable(string):bool $hasOriginal
     *
     * @return Generator<int,OccurrenceSlot>
     */
    private function stream(
        RuleEvaluation $evaluation,
        array $exceptions,
        ReadWindow $window,
        callable $hasOriginal,
    ): Generator {
        $this->coverage($evaluation, $window);
        $policy = new OccurrenceExceptions();
        yield from $policy->replacements($exceptions, $window, $hasOriginal);
        $removed = $policy->removedKeys($exceptions);
        foreach ($this->originalSlots($evaluation, $window) as $slot) {
            if (!isset($removed[$slot->originalKey])) {
                yield $slot;
            }
        }
    }

    /**
     * @param list<OccurrenceException> $exceptions
     *
     * @return list<OccurrenceSlot>
     */
    public function evaluatePrepared(
        PreparedTimeRule $rule,
        ?RuleAnchor $anchor,
        array $exceptions,
        ReadWindow $window,
    ): array {
        $slots = $this->baseSlots($rule->evaluate($anchor, $window), $window);
        $slots = (new OccurrenceExceptions())->apply(
            $exceptions,
            $slots,
            $window,
            static fn(string $key): bool => null !== $rule->original($anchor, $key),
        );

        return array_values($slots);
    }

    /** @param list<OccurrenceException> $exceptions
     * @return Generator<int,OccurrenceSlot>
     */
    public function iteratePrepared(
        PreparedTimeRule $rule,
        ?RuleAnchor $anchor,
        array $exceptions,
        ReadWindow $window,
    ): Generator {
        yield from $this->stream(
            $rule->evaluate($anchor, $window),
            $exceptions,
            $window,
            static fn(string $key): bool => null !== $rule->original($anchor, $key),
        );
    }

    /** @param list<OccurrenceException> $exceptions
     * @param callable(OccurrenceTime):bool $accepts
     */
    public function anyBefore(
        RuleInput $input,
        array $exceptions,
        ?CivilDate $dateUntil,
        ?DateTimeImmutable $utcUntil,
        callable $accepts,
    ): bool {
        return null !== $this->matchingBefore($input, $exceptions, $dateUntil, $utcUntil, $accepts);
    }

    /** A positive witness, or the earliest matching time when an order is supplied.
     * No arbitrary finite evaluation horizon is substituted for the authored lifetime.
     *
     * @param list<OccurrenceException> $exceptions
     * @param callable(OccurrenceTime):bool $accepts
     */
    public function matchingBefore(
        RuleInput $input,
        array $exceptions,
        ?CivilDate $dateUntil,
        ?DateTimeImmutable $utcUntil,
        callable $accepts,
        ?ViewerOrder $order = null,
    ): ?OccurrenceTime {
        $rule = $this->searchable($input);
        $match = $this->replacementMatch($input, $rule, $exceptions, $dateUntil, $utcUntil, $accepts, $order);
        if (null === $order && null !== $match) {
            return $match;
        }
        foreach ($this->originals($rule, $exceptions, $dateUntil, $utcUntil, $input->anchor) as $slot) {
            if ($accepts($slot->time)) {
                $match = $this->earlier($match, $slot->time, $order);
                if (null === $order || $rule instanceof ChronologicalTimeRule) {
                    break;
                }
            }
        }

        return $match;
    }

    private function searchable(RuleInput $input): SearchableTimeRule
    {
        $rule = $this->prepare($input);
        if (!$rule instanceof SearchableTimeRule) {
            throw new OperationFailed(
                'time.search_capability_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        if (null !== $input->anchor) {
            $rule->original($input->anchor, 'unit');
        }

        return $rule;
    }

    /** Schema/semantic fingerprint validation precedes preparation in the capturing caller. */
    public function prepare(RuleInput $rule): PreparedTimeRule
    {
        $provider = $this->providers->require($rule->provider);

        return $provider instanceof PreparedTimeRuleProvider
            ? $provider->prepare($rule)
            : new ProviderRulePlan(
                $provider, $rule,
            );
    }

    /** @param list<OccurrenceException> $exceptions
     * @param callable(OccurrenceTime):bool $accepts
     */
    private function replacementMatch(
        RuleInput $input,
        SearchableTimeRule $rule,
        array $exceptions,
        ?CivilDate $dateUntil,
        ?DateTimeImmutable $utcUntil,
        callable $accepts,
        ?ViewerOrder $order,
    ): ?OccurrenceTime {
        $changes = (new OccurrenceExceptions())->apply(
            $exceptions,
            [],
            null,
            static fn(string $key): bool => null !== $rule->original($input->anchor, $key),
        );
        $match = null;
        foreach ($changes as $slot) {
            if ($slot->time->startsBefore($dateUntil, $utcUntil) && $accepts($slot->time)) {
                $match = $this->earlier($match, $slot->time, $order);
                if (null === $order) {
                    return $match;
                }
            }
        }

        return $match;
    }

    private function earlier(?OccurrenceTime $match, OccurrenceTime $time, ?ViewerOrder $order): OccurrenceTime
    {
        return null === $match || null === $order || $order->key($time) < $order->key($match) ? $time : $match;
    }

    /** @param list<OccurrenceException> $exceptions
     * @return Generator<int,OccurrenceSlot>
     */
    private function originals(
        SearchableTimeRule $rule,
        array $exceptions,
        ?CivilDate $dateUntil,
        ?DateTimeImmutable $utcUntil,
        ?RuleAnchor $anchor,
    ): Generator {
        $seen = [];
        $changes = new OccurrenceExceptions();
        foreach ($rule->originalsBefore($anchor, $dateUntil, $utcUntil) as $slot) {
            if (isset($seen[$slot->originalKey])) {
                throw new OperationFailed('evaluation.duplicate_original_key');
            }
            $seen[$slot->originalKey] = true;
            if (!$slot->time->startsBefore($dateUntil, $utcUntil)) {
                throw new OperationFailed('evaluation.provider_outside_coverage');
            }
            if ($changes->keepsOriginal($slot->originalKey, $exceptions)) {
                yield $slot;
            }
        }
    }

    /** Finite fixed originals and authored exceptions, without a fabricated evaluation window.
     * This history capability does not traverse recurring rules.
     *
     * @param list<OccurrenceException> $exceptions
     *
     * @return list<OccurrenceSlot>
     */
    public function fixedHistory(RuleInput $input, array $exceptions): array
    {
        $rule = $this->prepare($input);
        if (!$rule instanceof FixedRulePlan) {
            throw new OperationFailed(
                'time.history_capability_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $time = $rule->original($input->anchor, 'unit');
        $slots = null === $time ? [] : ['unit' => new OccurrenceSlot('unit', $time)];

        return array_values(
            (new OccurrenceExceptions())->apply(
                $exceptions,
                $slots,
                null,
                static fn(string $key): bool => null !== $rule->original($input->anchor, $key),
            ),
        );
    }
}

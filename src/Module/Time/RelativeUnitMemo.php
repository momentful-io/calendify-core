<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use WeakMap;

/** One operation's bounded pure unit reuse; current targets/authority are always constructed outside it.
 * @internal
 */
final class RelativeUnitMemo
{
    /** @var array<string,array{string,list<OccurrenceSlot>}> */
    private array $entries = [];
    /** @var WeakMap<PreparedRuleDefinition,array{string,string}> */
    private readonly WeakMap $signatures;

    /** @param array<string,true> $providers Explicit identity-independent shared-unit capabilities */
    public function __construct(
        private readonly SeriesEvaluator $evaluator,
        private readonly array $providers,
        private readonly ReadWindow $window,
        private readonly ?int $maxEntries = null,
    ) {
        $this->signatures = new WeakMap();
    }

    /** Reuse only an identical immutable rule and anchor within this read operation.
     * @return list<OccurrenceSlot>
     */
    public function evaluate(PreparedRuleDefinition $definition, RuleAnchor $anchor): array
    {
        if (!isset($this->providers[$definition->rule->provider])
            || 'relative' !== $definition->rule->fields['shape']) {
            return $this->evaluator->evaluatePrepared(
                $definition->prepared,
                $anchor,
                $definition->exceptions,
                $this->window,
            );
        }
        [$digest, $signature] = $this->signature($definition);
        $key = $digest . json_encode(
            [(string) $anchor->date, $anchor->timezone, $anchor->offsetDays, $anchor->offsetSeconds],
            \JSON_THROW_ON_ERROR,
        );
        if (isset($this->entries[$key]) && $this->entries[$key][0] === $signature) {
            return $this->entries[$key][1];
        }
        $slots = $this->evaluator->evaluatePrepared(
            $definition->prepared,
            $anchor,
            $definition->exceptions,
            $this->window,
        );
        // A streaming fallback shares pure work across batches without retaining every
        // installation unit. Ordinary canonical operations keep their existing scope.
        if (null !== $this->maxEntries && \count($this->entries) >= $this->maxEntries) {
            array_shift($this->entries);
        }
        $this->entries[$key] = [$signature, $slots];

        return $slots;
    }

    /** Exact captured source semantics, excluding only identities promised irrelevant by the capability.
     * @return array{string,string} Digest plus complete bytes, so a digest collision never reuses other times
     */
    private function signature(PreparedRuleDefinition $definition): array
    {
        if (isset($this->signatures[$definition])) {
            return $this->signatures[$definition];
        }
        $rule = $definition->rule;
        $raw = serialize(
            [
                $rule->provider,
                $rule->fields,
                $rule->parameters,
                array_map(static fn($exception): array => $exception->temporalInputs(), $definition->exceptions),
            ],
        );
        $value = [hash('sha256', $raw, true), $raw];
        $this->signatures[$definition] = $value;

        return $value;
    }
}

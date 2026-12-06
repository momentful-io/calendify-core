<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Evaluation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\RelativeUnitMemo;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Generator;

/** Evaluate one run's complete paths, providers and exceptions within the current operation.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class RunUnitEvaluation
{
    public function __construct(private SeriesEvaluator $evaluator, private ?RelativeUnitMemo $memo = null) {}

    /**
     * @param array<string, array<string, mixed>> $graph
     * @param array<string, list<PreparedRuleDefinition>> $definitions
     *
     * @return list<TemporalOccurrence>
     */
    public function evaluate(
        PersonalRunSource $run,
        array $graph,
        array $definitions,
        PersonalIgnoreSet $ignores,
        ReadWindow $window,
    ): array {
        return iterator_to_array($this->iterate($run, $graph, $definitions, $ignores, $window, false), false);
    }

    /** @param array<string,array<string,mixed>> $graph
     * @param array<string,list<PreparedRuleDefinition>> $definitions
     *
     * @return Generator<int,TemporalOccurrence>
     */
    public function iterate(
        PersonalRunSource $run,
        array $graph,
        array $definitions,
        PersonalIgnoreSet $ignores,
        ReadWindow $window,
        bool $stream = true,
    ): Generator {
        foreach ($graph as $path => $leaf) {
            foreach ($definitions['p' . $leaf['id']] ?? [] as $definition) {
                $anchor = new RuleAnchor(
                    $run->id, $run->collection, $run->anchor, $run->timezone, PlacementPath::fromString($path),
                    (int) $leaf['composed_days'], (int) $leaf['composed_seconds'],
                );
                if ('relative' !== $definition->rule->fields['shape']
                    && (0 !== $anchor->offsetDays
                        || 0 !== $anchor->offsetSeconds)) {
                    throw new OperationFailed(
                        'time.fixed_anchor_offset_unsupported',
                        failureKind: FailureKind::Unavailable,
                        failureCode: 'capability.unavailable',
                    );
                }
                $slots = $stream ? $this->evaluator->iteratePrepared(
                    $definition->prepared,
                    $anchor,
                    $definition->exceptions,
                    $window,
                )
                    : $this->slots($definition, $anchor, $window);
                foreach ($slots as $slot) {
                    $target = SelectionTarget::personal(
                        $definition->rule->content,
                        $definition->rule->series,
                        $slot->originalKey,
                        $run->id,
                        $anchor->path,
                    );
                    if (!$ignores->target($target)) {
                        yield new TemporalOccurrence($target, $slot->time);
                    }
                }
            }
        }
    }

    /** @return list<OccurrenceSlot> */
    private function slots(PreparedRuleDefinition $definition, RuleAnchor $anchor, ReadWindow $window): array
    {
        return null !== $this->memo
            ? $this->memo->evaluate($definition, $anchor)
            : $this->evaluator->evaluatePrepared($definition->prepared, $anchor, $definition->exceptions, $window);
    }
}

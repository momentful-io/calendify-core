<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Evaluation;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Module\Personal\Read\PersonalRuleScope;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Generator;

/** Each deduplicated required public series completes before exact original/ignore filtering.
 * @internal
 */
final readonly class PublicUnitEvaluation
{
    public function __construct(private SeriesEvaluator $evaluator) {}

    /**
     * @param array<string, list<PreparedRuleDefinition>> $definitions
     * @param array<string,true> $sharedContents public UUID set of units read through shared facts
     *
     * @return list<TemporalOccurrence>
     */
    public function evaluate(
        PersonalReadPlan $plan,
        array $definitions,
        PersonalRuleScope $scope,
        ReadWindow $window,
        array $sharedContents = [],
    ): array {
        return iterator_to_array($this->iterate($plan, $definitions, $scope, $window, $sharedContents, false), false);
    }

    /** @param array<string,list<PreparedRuleDefinition>> $definitions
     * @param array<string,true> $sharedContents
     *
     * @return Generator<int,TemporalOccurrence>
     */
    public function iterate(
        PersonalReadPlan $plan,
        array $definitions,
        PersonalRuleScope $scope,
        ReadWindow $window,
        array $sharedContents = [],
        bool $stream = true,
    ): Generator {
        foreach ($definitions as $rules) {
            foreach ($rules as $definition) {
                $rule = $definition->rule;
                if (!$this->publicRule($rule, $scope, $sharedContents)) {
                    continue;
                }
                $slots = $stream ? $this->evaluator->iteratePrepared(
                    $definition->prepared,
                    null,
                    $definition->exceptions,
                    $window,
                )
                    : $this->evaluator->evaluatePrepared($definition->prepared, null, $definition->exceptions, $window);
                foreach ($slots as $slot) {
                    $target = SelectionTarget::occurrence($rule->content, $rule->series, $slot->originalKey);
                    if ($scope->includes($target) && !$plan->ignores->target($target)) {
                        yield new TemporalOccurrence($target, $slot->time);
                    }
                }
                $plan->context->append(
                    'public-output',
                    [(string) $rule->content, (string) $rule->series, bin2hex($definition->fingerprint)],
                );
            }
        }
    }

    /** @param array<string,true> $shared */
    private function publicRule(RuleInput $rule, PersonalRuleScope $scope, array $shared): bool
    {
        return !isset($shared[(string) $rule->content]) && 'relative' !== $rule->fields['shape']
            && $scope->publicRule(
                $rule->content,
                $rule->series,
            );
    }
}

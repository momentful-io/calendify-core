<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Sabre\VObject\Version;

/** Pure built-in provider; existing registry/evaluator own overrides, fingerprints and persistence. */
final readonly class RecurrenceRuleProvider implements PreparedTimeRuleProvider
{
    /** Stable installed key of this supplied time provider. */
    public const string KEY = 'calendify.recurrence';

    public function describe(): RuleProviderDefinition
    {
        return new RuleProviderDefinition(self::KEY, '1', 'urn:calendify:payload:time-recurrence:1');
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/time-recurrence-1.schema.json');
    }

    public function temporalInputs(RuleInput $rule): array
    {
        $plan = RecurrenceRulePlan::fromFields($rule->fields);

        return [$plan->rule->value(), Version::VERSION];
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        return $this->prepare($rule)->evaluate($rule->anchor, $window);
    }

    public function prepare(RuleInput $definition): PreparedTimeRule
    {
        return RecurrenceRulePlan::fromFields($definition->fields);
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        return $this->prepare($rule)->original($rule->anchor, $originalKey);
    }
}

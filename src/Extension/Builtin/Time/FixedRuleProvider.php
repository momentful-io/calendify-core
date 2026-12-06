<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;

/** Supplied single absolute occurrence provider, preserving DATE, unknown-time and UTC semantics. */
final class FixedRuleProvider implements PreparedTimeRuleProvider
{
    /** Stable installed key of this supplied time provider. */
    public const string KEY = 'calendify.fixed';

    public function describe(): RuleProviderDefinition
    {
        return new RuleProviderDefinition(self::KEY, '1', 'urn:calendify:payload:time-fixed:1');
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/time-fixed-1.schema.json');
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        $time = $this->original($rule, 'unit');

        return new RuleEvaluation(
            $window,
            null !== $time && $time->overlaps($window) ? [new OccurrenceSlot('unit', $time)] : [],
            true,
        );
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        $this->temporalInputs($rule);

        return 'unit' === $originalKey ? OccurrenceTime::fromColumns($rule->fields) : null;
    }

    public function temporalInputs(RuleInput $rule): array
    {
        if ('gregorian' !== $rule->fields['calendar_key'] || 'default' !== $rule->fields['variant_key']
            || null !== $rule->fields['rrule']
            || null !== $rule->fields['offset_days']) {
            throw new OperationFailed('time.unsupported_fixed_definition');
        }

        return [];
    }

    public function prepare(RuleInput $definition): PreparedTimeRule
    {
        $this->temporalInputs($definition);

        return new FixedRulePlan(OccurrenceTime::fromColumns($definition->fields));
    }
}

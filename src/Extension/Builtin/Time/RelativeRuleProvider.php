<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RelativeUnitReadProvider;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Calendify\Core\Shared\Json\StrictJson;
use stdClass;

/** Evaluate relative rules through the shared relative-unit read layout.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class RelativeRuleProvider implements RelativeUnitReadProvider
{
    /** Stable installed key of this supplied time provider. */
    public const string KEY = 'calendify.relative';

    public function describe(): RuleProviderDefinition
    {
        return new RuleProviderDefinition(self::KEY, '1', 'urn:calendify:payload:time-relative:1');
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(\dirname(__DIR__, 4) . '/resources/schema/time-relative-1.schema.json');
    }

    public function supportsRelativeUnitReading(): bool
    {
        return true;
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        return $this->prepare($rule)->evaluate($rule->anchor, $window);
    }

    public function prepare(RuleInput $rule): PreparedTimeRule
    {
        return new RelativeRulePlan($this->definition($rule));
    }

    public function definition(RuleInput $rule): RelativeTimeDefinition
    {
        [$shape, $clock, $days] = $this->temporalInputs($rule);

        return 'zoned' === $shape
            ? RelativeTimeDefinition::zoned(
                $this->integer($rule->fields['offset_days']),
                $clock ?? throw new InvalidInput('time.relative_clock_required'),
                null === $rule->fields['duration_seconds'] ? null : $this->integer($rule->fields['duration_seconds']),
                (string) $rule->fields['duration_mode'],
                FoldPolicy::from((string) $rule->fields['fold_policy']),
                FoldPolicy::from((string) $rule->fields['end_fold_policy']),
                (string) $rule->fields['gap_policy'],
            )
            : RelativeTimeDefinition::date($this->integer($rule->fields['offset_days']), $days, 'unknown' === $shape);
    }

    /** @return array{string,?string,?int} */
    public function temporalInputs(RuleInput $rule): array
    {
        if ('relative' !== $rule->fields['shape'] || 'gregorian' !== $rule->fields['calendar_key']
            || 'default' !== $rule->fields['variant_key']
            || null !== $rule->fields['rrule']
            || null !== $rule->fields['timezone']
            || null === $rule->fields['offset_days']) {
            throw new OperationFailed('time.unsupported_relative_definition');
        }
        foreach (['start_date', 'end_date', 'local_start', 'local_end', 'start_utc', 'end_utc'] as $field) {
            if (null !== $rule->fields[$field]) {
                throw new OperationFailed('time.unsupported_relative_definition');
            }
        }

        return $this->payload($rule);
    }

    /** @return array{string,?string,?int} */
    private function payload(RuleInput $rule): array
    {
        $root = (new StrictJson())->decode($rule->parameters);
        if (!$root instanceof stdClass || ($root->schema ?? null) !== 'urn:calendify:payload:time-relative:1'
            || !($root->data ?? null) instanceof stdClass) {
            throw new OperationFailed('time.unsupported_relative_definition');
        }
        $data = $root->data;
        $shape = $data->shape ?? null;
        $clock = $data->clock ?? null;
        $days = $data->durationDays ?? null;
        if (!\in_array($shape, ['date', 'unknown', 'zoned'], true) || (null !== $clock && !\is_string($clock))
            || (null !== $days && !\is_int($days))) {
            throw new OperationFailed('time.unsupported_relative_definition');
        }

        return [$shape, $clock, $days];
    }

    private function integer(?string $value): int
    {
        if (null === $value || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value)) {
            throw new OperationFailed('time.unsupported_relative_definition');
        }

        return (int) $value;
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        return $this->prepare($rule)->original($rule->anchor, $originalKey);
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RelativeUnitReadProvider;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Trusted synthetic provider; production payloads and variants are not reinterpreted. */
final class RelativeTimeProvider implements RelativeUnitReadProvider
{
    public bool $nativeReading = true;
    public int $preparations = 0;
    public int $evaluations = 0;
    public string $mode = 'normal';
    /** @var (Closure():void)|null */
    public ?Closure $beforeEvaluation = null;

    public function supportsRelativeUnitReading(): bool
    {
        return $this->nativeReading && 'normal' === $this->mode && null === $this->beforeEvaluation;
    }

    public function describe(): RuleProviderDefinition
    {
        return new RuleProviderDefinition('example.relative', '1', 'urn:example:payload:relative:1');
    }

    public function schemas(): iterable
    {
        yield (string) file_get_contents(__DIR__ . '/../resources/relative-1.schema.json');
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        return $this->prepare($rule)->evaluate($rule->anchor, $window);
    }

    public function prepare(RuleInput $rule): PreparedTimeRule
    {
        ++$this->preparations;
        $inputs = $this->temporalInputs($rule);
        $definition = 'zoned' === $inputs[0]
            ? RelativeTimeDefinition::zoned(
                (int) $rule->fields['offset_days'],
                $inputs[1] ?? throw new InvalidArgumentException('example.clock_required'),
                null === $rule->fields['duration_seconds'] ? null : (int) $rule->fields['duration_seconds'],
                (string) $rule->fields['duration_mode'],
                FoldPolicy::from((string) $rule->fields['fold_policy']),
                FoldPolicy::from((string) $rule->fields['end_fold_policy']),
                (string) $rule->fields['gap_policy'],
            )
            : RelativeTimeDefinition::date((int) $rule->fields['offset_days'], $inputs[2], 'unknown' === $inputs[0]);

        return new RelativeRulePlan($definition, $this);
    }

    /** @return array{string, ?string, ?int} */
    public function temporalInputs(RuleInput $rule): array
    {
        if ('relative' !== $rule->fields['shape'] || 'gregorian' !== $rule->fields['calendar_key']
            || 'default' !== $rule->fields['variant_key']
            || null !== $rule->fields['rrule']
            || null !== $rule->fields['timezone']) {
            throw new DomainException('example.unsupported_relative');
        }
        $data = json_decode($rule->parameters, true, flags: \JSON_THROW_ON_ERROR)['data'];

        return [$data['shape'], $data['clock'] ?? null, $data['durationDays'] ?? null];
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        return $this->prepare($rule)->original($rule->anchor, $originalKey);
    }
}

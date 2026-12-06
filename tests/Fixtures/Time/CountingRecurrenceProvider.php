<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\RecurrenceRuleProvider;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use DomainException;
use Generator;

/** Real Sabre recurrence with a synthetic iteration counter and a late fault. */
final class CountingRecurrenceProvider implements PreparedTimeRuleProvider
{
    public int $yielded = 0;
    public int $originalLookups = 0;
    /** @var list<string> */
    public array $originalKeys = [];
    public bool $armed = false;

    public function describe(): RuleProviderDefinition
    {
        return (new RecurrenceRuleProvider())->describe();
    }

    public function schemas(): iterable
    {
        return (new RecurrenceRuleProvider())->schemas();
    }

    public function temporalInputs(RuleInput $rule): array
    {
        return (new RecurrenceRuleProvider())->temporalInputs($rule);
    }

    public function prepare(RuleInput $rule): PreparedTimeRule
    {
        return new class ((new RecurrenceRuleProvider())->prepare($rule), $this) implements PreparedTimeRule {
            public function __construct(
                private readonly PreparedTimeRule $rule,
                private readonly CountingRecurrenceProvider $counter,
            ) {}

            public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
            {
                $evaluation = $this->rule->evaluate($anchor, $window);
                $slots = function () use ($evaluation): Generator {
                    foreach ($evaluation->slots as $slot) {
                        ++$this->counter->yielded;
                        if ($this->counter->armed && $this->counter->yielded > 100) {
                            throw new DomainException('synthetic.export_materialized_excess');
                        }
                        yield $slot;
                    }
                };

                return new RuleEvaluation($evaluation->coveredWindow, $slots(), $evaluation->complete);
            }

            public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime
            {
                return $this->rule->original($anchor, $originalKey);
            }
        };
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        return $this->prepare($rule)->evaluate($rule->anchor, $window);
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        ++$this->originalLookups;
        $this->originalKeys[] = $originalKey;

        return $this->prepare($rule)->original($rule->anchor, $originalKey);
    }
}

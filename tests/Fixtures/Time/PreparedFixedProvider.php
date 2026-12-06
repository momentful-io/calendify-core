<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Closure;
use DomainException;
use Generator;

/** Real fixed compilation with synthetic counters/fault scheduling, through the optional registry contract. */
final class PreparedFixedProvider implements PreparedTimeRuleProvider
{
    public int $preparations = 0;
    public int $evaluations = 0;
    public string $mode = 'normal';
    /** @var (Closure():void)|null */
    public ?Closure $beforeEvaluation = null;

    public function describe(): RuleProviderDefinition
    {
        return (new FixedRuleProvider())->describe();
    }

    public function schemas(): iterable
    {
        return (new FixedRuleProvider())->schemas();
    }

    public function temporalInputs(RuleInput $rule): array
    {
        return (new FixedRuleProvider())->temporalInputs($rule);
    }

    public function prepare(RuleInput $definition): PreparedTimeRule
    {
        ++$this->preparations;

        return new class ((new FixedRuleProvider())->prepare($definition), $this) implements PreparedTimeRule {
            public function __construct(
                private readonly PreparedTimeRule $plan,
                private readonly PreparedFixedProvider $fixture,
            ) {}

            public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
            {
                ++$this->fixture->evaluations;
                ($this->fixture->beforeEvaluation ?? static function (): void {})();
                $result = $this->plan->evaluate($anchor, $window);
                $slots = function () use ($result): Generator {
                    foreach ($result->slots as $slot) {
                        yield $slot;
                        if ('duplicate' === $this->fixture->mode) {
                            yield $slot;
                        }
                        if ('throw-after-first' === $this->fixture->mode) {
                            throw new DomainException('invented.partial_failure');
                        }
                    }
                };

                return new RuleEvaluation($window, $slots(), 'incomplete' !== $this->fixture->mode);
            }

            public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime
            {
                return $this->plan->original($anchor, $originalKey);
            }
        };
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        return $this->prepare($rule)->evaluate($rule->anchor, $window);
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        return $this->prepare($rule)->original($rule->anchor, $originalKey);
    }
}

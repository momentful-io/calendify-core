<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\RuleProviderDefinition;
use Calendify\Core\Extension\Contract\Time\TimeRuleProvider;
use Closure;
use DomainException;
use Generator;

/** Deterministic fault/interleaving provider, installed through the real registry. */
final class ControlledTimeProvider implements TimeRuleProvider
{
    public int $evaluations = 0;
    /** @var (Closure(): void)|null */
    public ?Closure $beforeEvaluation = null;

    public function __construct(
        public string $mode = 'normal',
        private readonly string $version = '1',
        private readonly string $payloadSchema = 'urn:calendify:payload:time-fixed:1',
    ) {}

    public function describe(): RuleProviderDefinition
    {
        return new RuleProviderDefinition('calendify.fixed', $this->version, $this->payloadSchema);
    }

    public function schemas(): iterable
    {
        foreach ((new FixedRuleProvider())->schemas() as $schema) {
            yield str_replace('urn:calendify:payload:time-fixed:1', $this->payloadSchema, $schema);
        }
    }

    public function temporalInputs(RuleInput $rule): array
    {
        return (new FixedRuleProvider())->temporalInputs($rule);
    }

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation
    {
        ++$this->evaluations;
        ($this->beforeEvaluation ?? static function (): void {})();
        $result = (new FixedRuleProvider())->evaluate($rule, $window);
        $slots = function () use ($result): Generator {
            foreach ($result->slots as $slot) {
                yield $slot;
                if ('duplicate' === $this->mode) {
                    yield $slot;
                }
                if ('throw-after-first' === $this->mode) {
                    throw new DomainException('invented.partial_failure');
                }
            }
        };

        return new RuleEvaluation($window, $slots(), 'incomplete' !== $this->mode);
    }

    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime
    {
        return (new FixedRuleProvider())->original($rule, $originalKey);
    }
}

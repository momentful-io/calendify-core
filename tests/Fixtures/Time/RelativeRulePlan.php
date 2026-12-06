<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Time;

use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use DomainException;
use Generator;

/** Immutable definition with mutable fixture instrumentation only. */
final readonly class RelativeRulePlan implements PreparedTimeRule
{
    public function __construct(private RelativeTimeDefinition $definition, private RelativeTimeProvider $fixture) {}

    public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
    {
        ++$this->fixture->evaluations;
        ($this->fixture->beforeEvaluation ?? static function (): void {})();
        $time = $this->original($anchor, 'unit');
        $slots = function () use ($time, $window): Generator {
            if (null !== $time && $time->overlaps($window) && 'zero' !== $this->fixture->mode) {
                yield new OccurrenceSlot('unit', $time);
                if ('duplicate' === $this->fixture->mode) {
                    yield new OccurrenceSlot('unit', $time);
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
        if (null === $anchor) {
            throw new DomainException('example.anchor_required');
        }

        return 'unit' !== $originalKey
            ? null
            : $this->definition->resolve(
                $anchor->date,
                $anchor->timezone,
                $anchor->offsetDays,
                $anchor->offsetSeconds,
            );
    }
}

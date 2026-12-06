<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Value\Definition\RelativeTimeDefinition;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;

/** One authored definition, resolved independently for each existing live run/placement anchor. */
final readonly class RelativeRulePlan implements PreparedTimeRule
{
    public function __construct(private RelativeTimeDefinition $definition) {}

    public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
    {
        $time = $this->original($anchor, 'unit');

        return new RuleEvaluation(
            $window,
            null !== $time && $time->overlaps($window) ? [new OccurrenceSlot('unit', $time)] : [],
            true,
        );
    }

    public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime
    {
        if (null === $anchor) {
            throw new OperationFailed('time.anchor_required');
        }

        return 'unit' === $originalKey ? $this->definition->resolve(
            $anchor->date,
            $anchor->timezone,
            $anchor->offsetDays,
            $anchor->offsetSeconds,
        ) : null;
    }
}

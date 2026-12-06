<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Builtin\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\ChronologicalTimeRule;
use Calendify\Core\Extension\Contract\Time\OccurrenceSlot;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use DateTimeImmutable;

/** Authoritative absolute bounds stay absolute; nonzero relative placement transforms are unsupported. */
final readonly class FixedRulePlan implements ChronologicalTimeRule
{
    public function __construct(private OccurrenceTime $time) {}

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
        if (null !== $anchor && (0 !== $anchor->offsetDays || 0 !== $anchor->offsetSeconds)) {
            throw new OperationFailed(
                'time.fixed_anchor_offset_unsupported',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return 'unit' === $originalKey ? $this->time : null;
    }

    public function originalsBefore(?RuleAnchor $anchor, ?CivilDate $dateUntil, ?DateTimeImmutable $utcUntil): iterable
    {
        $time = $this->original($anchor, 'unit');
        if (null !== $time && $time->startsBefore($dateUntil, $utcUntil)) {
            yield new OccurrenceSlot('unit', $time);
        }
    }
}

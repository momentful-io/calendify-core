<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;

/** Same logical identity/time for direct, cold and warm evaluation paths. */
final readonly class TemporalOccurrence
{
    public function __construct(public SelectionTarget $target, public OccurrenceTime $time) {}
}

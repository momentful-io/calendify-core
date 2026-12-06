<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;

/** Immutable validated definition shared within one Core read; evaluation uses the current Core window and exceptions. */
interface PreparedTimeRule
{
    public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation;

    public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime;
}

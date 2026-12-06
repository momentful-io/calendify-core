<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;

/** Iteration must finish successfully before Core can publish a completeness promise. */
final readonly class RuleEvaluation
{
    /** @param iterable<OccurrenceSlot> $slots */
    public function __construct(public ReadWindow $coveredWindow, public iterable $slots, public bool $complete) {}
}

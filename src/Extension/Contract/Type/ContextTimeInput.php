<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;

/** Explicit local bounds awaiting an authorized context timezone; never a stored time-rule kind. */
final readonly class ContextTimeInput
{
    public function __construct(
        public string $localStart,
        public ?string $localEnd,
        public FoldPolicy $startFold = FoldPolicy::Reject,
        public FoldPolicy $endFold = FoldPolicy::Later,
        public string $durationMode = 'wall',
    ) {}

    public function resolve(string $timezone): FixedTimeDefinition
    {
        return FixedTimeDefinition::zoned(
            $this->localStart,
            $this->localEnd,
            $timezone,
            $this->startFold,
            $this->endFold,
            $this->durationMode,
        );
    }
}

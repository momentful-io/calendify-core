<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;

/** Immutable plugin evaluation slot retaining the original logical occurrence identity and resolved time. */
final readonly class OccurrenceSlot
{
    public function __construct(public string $originalKey, public OccurrenceTime $time)
    {
        if (!preg_match('/\A[\x20-\x7e]{1,160}\z/', $originalKey)) {
            throw new InvalidInput('selection.invalid_original_key');
        }
    }
}

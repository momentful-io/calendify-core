<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

/** Replace placement fields, preserving placement/child identity and authored time. */
final readonly class MembershipEditInput
{
    public function __construct(
        public string $child,
        public int $position = 0,
        public ?int $offsetDays = null,
        public ?int $offsetSeconds = null,
    ) {}
}

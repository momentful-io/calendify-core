<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

final readonly class MembershipInput
{
    public function __construct(
        public string $requestId,
        public string $child,
        public int $position = 0,
        public ?int $offsetDays = null,
        public ?int $offsetSeconds = null,
    ) {}
}

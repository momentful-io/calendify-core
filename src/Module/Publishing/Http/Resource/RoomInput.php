<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

/** One association change; remove never deletes the reusable location or changes sessions. */
final readonly class RoomInput
{
    public function __construct(
        public string $locationId,
        public ?string $liveStreamUrl = null,
        public bool $remove = false,
    ) {}
}

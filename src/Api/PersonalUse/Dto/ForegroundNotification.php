<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\Value\Identity;

/** One currently admitted reminder or system-message result for foreground display. */
final readonly class ForegroundNotification
{
    public function __construct(
        public string $id,
        public string $type,
        public string $title,
        public ?Identity $publication = null,
    ) {}
}

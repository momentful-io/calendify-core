<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** An admitted object's release state shares its UUID and version; it has no separate storage identity. */
final readonly class PublicationState
{
    public function __construct(
        public Identity $id,
        public string $version,
        public string $visibility,
        public string $state,
    ) {}
}

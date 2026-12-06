<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Page projection of an account in its publishing role, using the same account UUID. */
final readonly class Publisher
{
    public function __construct(
        public Identity $id,
        public string $name,
        public string $visibility,
        public string $version,
        public string $biography = '',
        public ?string $website = null,
        public bool $hasAvatar = false,
    ) {}
}

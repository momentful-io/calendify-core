<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authorized common public profile; login names, contact, preferences and security state stay private. */
final readonly class AccountProfile
{
    public function __construct(
        public Identity $id,
        public string $displayName,
        public string $visibility,
        public string $version,
        public string $biography,
        public ?string $website,
        public bool $hasAvatar,
        public string $kind,
    ) {}
}

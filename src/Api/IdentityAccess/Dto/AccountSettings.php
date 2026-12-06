<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Value\Identity;

/** Owner-only settings snapshot; no raw account payload, address, credential or security state. */
final readonly class AccountSettings
{
    public function __construct(
        public Identity $id,
        public string $version,
        public string $displayName,
        public string $profileVisibility,
        public AccountPreferences $preferences,
        public string $biography = '',
        public ?string $website = null,
        public bool $hasAvatar = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Value\Identity;

/** Current owner display/preferences projection; no biography, publisher, contact or credentials. */
final readonly class AccountDisplay
{
    public function __construct(
        public Identity $id,
        public string $username,
        public string $version,
        public string $displayName,
        public AccountPreferences $preferences,
        public bool $hasAvatar,
    ) {}
}

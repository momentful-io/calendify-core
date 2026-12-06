<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Optional, separately consented editorial grant in the exact ownership target scope. */
final readonly class OwnershipRole
{
    public function __construct(public Identity $id, public string $version)
    {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $version)) {
            throw new InvalidInput('ownership.invalid_role_version');
        }
    }
}

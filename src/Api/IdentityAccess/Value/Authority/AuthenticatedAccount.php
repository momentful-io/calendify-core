<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;

/** Trusted transport assertion, never an HTTP request DTO. Core rechecks current state. */
final readonly class AuthenticatedAccount
{
    public function __construct(
        public Identity $id,
        public string $securityVersion,
        public ?Identity $clientCredential = null,
        public ?Identity $sessionFamily = null,
    ) {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $securityVersion)) {
            throw new InvalidInput('authentication.invalid_version');
        }
        if (null !== $clientCredential && null !== $sessionFamily) {
            throw new InvalidInput('authentication.ambiguous_purpose');
        }
    }
}

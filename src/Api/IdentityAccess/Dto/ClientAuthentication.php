<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use DateTimeImmutable;

/** Verified client authentication; expiry bounds derived access tokens. */
final readonly class ClientAuthentication
{
    public function __construct(public AuthenticatedAccount $actor, public DateTimeImmutable $expiresAt)
    {
        if (null === $actor->clientCredential) {
            throw new InvalidInput('authentication.client_binding_required');
        }
    }
}

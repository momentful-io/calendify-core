<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\AccessToken;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use DateTimeImmutable;
use LogicException;

/** Explicit human API credential delivery; never persist this result or browser-store it. */
final readonly class ApiSession
{
    public function __construct(
        public AuthenticatedAccount $actor,
        public AccessToken $access,
        public RefreshToken $refresh,
        public DateTimeImmutable $refreshExpiresAt,
    ) {}

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use DateTimeImmutable;
use LogicException;
use SensitiveParameter;

/** One explicit delivery result; persist only the trusted session binding, never this object. */
final readonly class SessionAuthentication
{
    public function __construct(
        public AuthenticatedAccount $actor,
        #[SensitiveParameter] public RefreshToken $refresh,
        public DateTimeImmutable $expiresAt,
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

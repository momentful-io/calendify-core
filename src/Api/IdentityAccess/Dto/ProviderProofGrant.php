<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use DateTimeImmutable;
use LogicException;
use SensitiveParameter;

/** Explicit credential delivery only; not an access/refresh credential or anonymous-session object. */
final readonly class ProviderProofGrant
{
    public function __construct(
        #[SensitiveParameter] private ProviderReauthenticationToken $proof,
        public SensitiveAccountAction $purpose,
        public DateTimeImmutable $expiresAt,
        public string $accountVersion,
    ) {}

    public function proof(): ProviderReauthenticationToken
    {
        return $this->proof;
    }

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

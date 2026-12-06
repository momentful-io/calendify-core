<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use LogicException;
use SensitiveParameter;

final readonly class UsernameInput
{
    public function __construct(
        public string $expectedVersion,
        public string $username,
        #[SensitiveParameter] private string $password,
        #[SensitiveParameter] private string $providerProof = '',
    ) {}

    public function proof(): ?ProviderReauthenticationToken
    {
        return '' === $this->providerProof ? null : ProviderReauthenticationToken::parse($this->providerProof);
    }

    public function password(): string
    {
        return $this->password;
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

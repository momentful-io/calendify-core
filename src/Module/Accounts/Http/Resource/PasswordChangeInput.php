<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use LogicException;
use SensitiveParameter;

final readonly class PasswordChangeInput
{
    public function __construct(
        #[SensitiveParameter] private string $currentPassword,
        #[SensitiveParameter] private string $newPassword,
        #[SensitiveParameter] private string $providerProof = '',
    ) {}

    public function proof(): ?ProviderReauthenticationToken
    {
        return '' === $this->providerProof ? null : ProviderReauthenticationToken::parse($this->providerProof);
    }

    public function currentPassword(): string
    {
        return $this->currentPassword;
    }

    public function newPassword(): string
    {
        return $this->newPassword;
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

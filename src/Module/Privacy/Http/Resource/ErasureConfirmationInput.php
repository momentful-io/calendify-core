<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use LogicException;
use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ErasureConfirmationInput
{
    public function __construct(
        #[Assert\Length(max: 1024)] #[SensitiveParameter] public string $password = '',
        #[Assert\IsTrue] public bool $confirmed = false,
        #[SensitiveParameter] private string $providerProof = '',
    ) {}

    public function proof(): ?ProviderReauthenticationToken
    {
        return '' === $this->providerProof ? null : ProviderReauthenticationToken::parse($this->providerProof);
    }

    /** @return array<string,bool> */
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

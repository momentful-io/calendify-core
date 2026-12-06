<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Explicit own-account linking; current-account and new-provider proofs are independent. */
interface LinkedProvidersInterface
{
    /** @return list<Dto\SocialProviderView> Current configured target choices, never account/profile data. */
    public function available(): array;

    public function begin(
        Value\Authority\AuthenticatedAccount $actor,
        string $provider,
        string $expectedVersion,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): string;

    public function complete(
        string $provider,
        #[SensitiveParameter] string $code,
        Value\Network\ClientAddress $address,
        ?Value\Authority\AuthenticatedAccount $currentActor = null,
    ): Dto\ProviderLinkResult;

    public function unlink(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $link,
        string $expectedVersion,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): void;
}

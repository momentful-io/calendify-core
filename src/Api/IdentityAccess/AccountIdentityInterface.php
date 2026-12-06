<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use SensitiveParameter;

/** Current identity changes; Core-bound provider proof serves social-only accounts. Profile/editorial audiences remain independent. */
interface AccountIdentityInterface
{
    public function username(
        Value\Authority\AuthenticatedAccount $actor,
        string $expectedVersion,
        string $username,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?Value\Social\ProviderReauthenticationToken $providerProof = null,
    ): void;

    /** Generic accepted result; verified email remains unchanged until confirmation. */
    public function requestEmail(
        Value\Authority\AuthenticatedAccount $actor,
        string $expectedVersion,
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?Value\Social\ProviderReauthenticationToken $providerProof = null,
    ): void;

    public function confirmEmail(#[SensitiveParameter] string $token, Value\Network\ClientAddress $address): void;
}

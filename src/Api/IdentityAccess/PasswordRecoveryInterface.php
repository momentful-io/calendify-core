<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use SensitiveParameter;

/** Shared password actions; outbound confirmation delivery is composed by the installed host. */
interface PasswordRecoveryInterface
{
    /** Generic accepted result; requests never disable an account or replace its password. */
    public function request(
        #[SensitiveParameter] string $email,
        Value\Network\ClientAddress $address,
        ?Dto\CaptchaAnswer $captcha = null,
    ): void;

    public function reset(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
    ): void;

    public function change(
        Value\Authority\AuthenticatedAccount $actor,
        #[SensitiveParameter] string $currentPassword,
        #[SensitiveParameter] string $newPassword,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?Value\Social\ProviderReauthenticationToken $providerProof = null,
    ): void;
}

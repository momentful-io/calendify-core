<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use SensitiveParameter;

/** Current stable-link signin through configured trusted browser providers; no caller-supplied subject. */
interface SocialAuthenticationInterface
{
    /** @return list<string> Enabled persistent provider namespaces; never client credentials. */
    public function configured(): array;

    /** @return list<Dto\SocialProviderView> Same configured sources with public presentation metadata. */
    public function providers(): array;

    /** Protected dispatch metadata only; completion independently checks account authority. */
    public function flow(string $provider): Value\Social\SocialFlow;

    /** Core generates state; transport retains its private verifier/context. Only the redirect URL is returned. */
    public function begin(
        string $provider,
        Value\Network\ClientAddress $address,
        ?Dto\CaptchaAnswer $captcha = null,
    ): string;

    /** Returns a trusted local assertion for existing session issuance; transport must not serialize it as a credential. */
    public function complete(
        string $provider,
        #[SensitiveParameter] string $code,
        Value\Network\ClientAddress $address,
    ): Value\Authority\AuthenticatedAccount;
}

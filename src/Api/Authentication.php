<?php

declare(strict_types=1);

namespace Calendify\Core\Api;

/** Authentication and own-account security operations. Optional facets are explicitly nullable. */
final readonly class Authentication
{
    public function __construct(
        public ?IdentityAccess\SocialHumanAccessInterface $apiSessions = null,
        public ?IdentityAccess\ClientAccessInterface $clientTokens = null,
        public ?IdentityAccess\SocialNativeSessionsInterface $browserSessions = null,
        public ?IdentityAccess\RegistrationInterface $registration = null,
        public ?IdentityAccess\PasswordRecoveryInterface $passwordRecovery = null,
        public ?IdentityAccess\AccountIdentityInterface $identityChanges = null,
        public ?IdentityAccess\SocialAuthenticationInterface $socialAuthentication = null,
        public ?IdentityAccess\ProviderProofInterface $providerProofs = null,
        public ?IdentityAccess\LinkedProvidersInterface $linkedProviders = null,
        public ?IdentityAccess\CaptchaInterface $captcha = null,
        public ?IdentityAccess\AccountErasureInterface $accountErasure = null,
    ) {}
}

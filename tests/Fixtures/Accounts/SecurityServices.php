<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Api\Host\ApiAuthenticationInterface;
use Calendify\Core\Api\Host\RequestLimitsInterface;
use Calendify\Core\Api\IdentityAccess\AccountIdentityInterface;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\ClientAccessInterface;
use Calendify\Core\Api\IdentityAccess\LinkedProvidersInterface;
use Calendify\Core\Api\IdentityAccess\PasswordRecoveryInterface;
use Calendify\Core\Api\IdentityAccess\ProviderProofInterface;
use Calendify\Core\Api\IdentityAccess\RegistrationInterface;
use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\SocialHumanAccessInterface;
use Calendify\Core\Api\IdentityAccess\SocialNativeSessionsInterface;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Authentication\AccessJwt;
use Calendify\Core\Module\Accounts\Authentication\ApiAccess;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use Calendify\Core\Module\Accounts\Authentication\HumanAccess;
use Calendify\Core\Module\Accounts\Authentication\Login;
use Calendify\Core\Module\Accounts\Authentication\LoginWorkflow;
use Calendify\Core\Module\Accounts\Authentication\PasswordBlocklist;
use Calendify\Core\Module\Accounts\Authentication\PasswordPolicy;
use Calendify\Core\Module\Accounts\Authentication\PasswordRecovery;
use Calendify\Core\Module\Accounts\Authentication\Sessions;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Accounts\Clients\ClientAccess;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Accounts\Configuration\RegistrationConfiguration;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Identity\IdentityChanges;
use Calendify\Core\Module\Accounts\Registration\Registration;
use Calendify\Core\Module\Accounts\Registration\RegistrationConfirmation;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Module\Accounts\Registration\RegistrationWorkflow;
use Calendify\Core\Module\Accounts\Social\LinkedProviders;
use Calendify\Core\Module\Accounts\Social\ProviderLinkWorkflow;
use Calendify\Core\Module\Accounts\Social\ProviderProofs;
use Calendify\Core\Module\Accounts\Social\ProviderProofWorkflow;
use Calendify\Core\Module\Accounts\Social\SocialAuthentication;
use Calendify\Core\Module\Accounts\Social\SocialLoginWorkflow;
use Calendify\Core\Module\Accounts\Social\SocialSignup;
use Calendify\Core\Module\Accounts\Social\SocialSignupWorkflow;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Shared\Security\SecurityLimits;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Synthetic security test subjects; this shipped helper is excluded from production dependency autoload.
 * Native/API purpose and lifetime stay distinct; no authentication or token policy is reimplemented.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SecurityServices
{
    private SecurityLimits $limits;

    /** @param array<string, int> $limits
     * @param list<string> $excludedDirectories Host project/cache/log directories, as for the existing Symfony adapter
     */
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        string $securityDirectory,
        #[SensitiveParameter] string $limiterKey,
        array $limits = [],
        array $excludedDirectories = [],
    ) {
        $this->limits = new SecurityLimits($securityDirectory, $limiterKey, $limits, $excludedDirectories);
    }

    public function nativeSessions(
        PasswordHasherInterface $hasher,
        #[SensitiveParameter] string $dummyHash,
        int $lifetimeSeconds = 43200,
        ?SocialAuthenticationInterface $social = null,
    ): SocialNativeSessionsInterface {
        return new Sessions(
            $this->login($hasher, $dummyHash),
            InjectedServices::make(SessionWorkflow::class, [$this->connection, $lifetimeSeconds]),
            $this->limits,
            $social,
        );
    }

    private function login(PasswordHasherInterface $hasher, #[SensitiveParameter] string $dummyHash): Login
    {
        return new Login(InjectedServices::make(LoginWorkflow::class, [$this->connection]),
            $hasher,
            $this->limits,
            $this->clock,
            $dummyHash);
    }

    /** Construct the current erasure subject with its real external log and cleanup participants.
     * @param list<AccountStateCleanup> $cleanup
     */
    public function accountErasure(
        PasswordHasherInterface $hasher,
        ErasureLog $log,
        array $cleanup = [],
    ): AccountErasure {
        return InjectedServices::make(
            AccountErasure::class,
            [$this->connection, $hasher, $this->clock, $this->limits, $log, new NullLogger(), $cleanup],
        );
    }

    public function registration(
        PasswordHasherInterface $hasher,
        ConfirmationDelivery $delivery,
        RegistrationConfiguration $configuration = new RegistrationConfiguration(),
        ?CaptchaInterface $captcha = null,
    ): RegistrationInterface {
        return new Registration(InjectedServices::make(RegistrationWorkflow::class, [$this->connection]),
            InjectedServices::make(RegistrationConfirmation::class, [$this->connection]),
            $hasher,
            $this->clock,
            new RegistrationPolicy(
                $configuration->blockedPasswords,
                $configuration->acceptRequests,
                $configuration->allowedEmailHosts,
                $configuration->blockedEmailHosts,
                $configuration->blockedUsernameFragments,
                new PasswordBlocklist(),
                $configuration->contextWords,
            ),
            $delivery,
            $this->limits,
            $captcha);
    }

    /** @param list<string> $blockedPasswords
     * @param list<string> $contextWords
     */
    public function passwordRecovery(
        PasswordHasherInterface $hasher,
        ConfirmationDelivery $delivery,
        array $blockedPasswords = [],
        array $contextWords = ['calendify', 'momentful'],
        ?CaptchaInterface $captcha = null,
    ): PasswordRecoveryInterface {
        return InjectedServices::make(PasswordRecovery::class, [
            $this->connection,
            $hasher,
            $this->clock,
            new PasswordPolicy(
                $blockedPasswords, $contextWords,
                new PasswordBlocklist(),
            ),
            $this->limits,
            $delivery,
            $captcha,
        ]);
    }

    public function identityChanges(
        PasswordHasherInterface $hasher,
        ConfirmationDelivery $delivery,
        RegistrationConfiguration $configuration = new RegistrationConfiguration(),
    ): AccountIdentityInterface {
        return InjectedServices::make(IdentityChanges::class, [
            $this->connection,
            $hasher,
            $this->clock,
            new RegistrationPolicy(
                $configuration->blockedPasswords,
                true,
                $configuration->allowedEmailHosts,
                $configuration->blockedEmailHosts,
                $configuration->blockedUsernameFragments,
                new PasswordBlocklist(),
                $configuration->contextWords,
            ),
            $this->limits,
            $delivery,
        ]);
    }

    /** @param array<array-key, mixed> $publicKeys Trusted installed Ed25519 public keys keyed by opaque ID */
    public function apiAccess(
        string $issuer,
        string $audience,
        string $currentKeyId,
        #[SensitiveParameter] string $signingKey,
        #[SensitiveParameter] array $publicKeys,
    ): ApiAuthenticationInterface {
        return InjectedServices::make(
            ApiAccess::class,
            [
                $this->connection,
                new AccessJwt($this->clock, $issuer, $audience, $currentKeyId, $signingKey, $publicKeys),
            ],
        );
    }

    /** @param array<array-key, mixed> $publicKeys Trusted installed Ed25519 public keys keyed by opaque ID */
    public function clientAccess(
        string $issuer,
        string $audience,
        string $currentKeyId,
        #[SensitiveParameter] string $signingKey,
        #[SensitiveParameter] array $publicKeys,
    ): ClientAccessInterface {
        return InjectedServices::make(
            ClientAccess::class,
            [
                $this->connection,
                new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->connection]), $this->limits),
                new ClientJwt($this->clock, $issuer, $audience, $currentKeyId, $signingKey, $publicKeys),
            ],
        );
    }

    /** @param array<array-key, mixed> $publicKeys Trusted installed Ed25519 public keys keyed by opaque ID */
    public function humanAccess(
        PasswordHasherInterface $hasher,
        #[SensitiveParameter] string $dummyHash,
        string $issuer,
        string $audience,
        string $currentKeyId,
        #[SensitiveParameter] string $signingKey,
        #[SensitiveParameter] array $publicKeys,
        ?SocialAuthenticationInterface $social = null,
    ): SocialHumanAccessInterface {
        return InjectedServices::make(
            HumanAccess::class,
            [
                $this->connection,
                new Sessions(
                    $this->login($hasher, $dummyHash),
                    InjectedServices::make(SessionWorkflow::class, [$this->connection, 2592000, 'api']),
                    $this->limits,
                    $social,
                ),
                new AccessJwt($this->clock, $issuer, $audience, $currentKeyId, $signingKey, $publicKeys),
                InjectedServices::make(Accounts::class, [$this->connection, $this->clock]),
            ],
        );
    }

    public function requestLimits(): RequestLimitsInterface
    {
        return $this->limits;
    }

    /** @param iterable<SocialBrowserProvider> $providers Trusted installed browser adapters. */
    public function socialAuthentication(
        iterable $providers,
        SocialSignupConfiguration $signup = new SocialSignupConfiguration(),
        RegistrationConfiguration $registration = new RegistrationConfiguration(),
        ?CaptchaInterface $captcha = null,
    ): SocialAuthenticationInterface {
        $identityPolicy = new RegistrationIdentityPolicy(
            $registration->allowedEmailHosts,
            $registration->blockedEmailHosts,
            $registration->blockedUsernameFragments,
        );
        $creation = $signup->enabled ? new SocialSignup(
            InjectedServices::make(SocialSignupWorkflow::class, [$this->connection, $signup, $identityPolicy]),
            $identityPolicy,
            $this->limits,
            $this->clock,
            $registration->acceptRequests,
            $signup,
            $captcha,
        ) : null;

        return new SocialAuthentication(InjectedServices::make(SocialLoginWorkflow::class, [$this->connection]),
            $this->limits, $this->clock, $providers, $creation);
    }

    /** @param iterable<SocialBrowserProvider> $providers */
    public function providerProofs(iterable $providers): ProviderProofInterface
    {
        return new ProviderProofs(
            InjectedServices::make(ProviderProofWorkflow::class, [$this->connection]),
            $this->limits,
            $this->clock,
            $providers,
        );
    }

    /** @param iterable<SocialBrowserProvider> $providers */
    public function linkedProviders(PasswordHasherInterface $hasher, iterable $providers): LinkedProvidersInterface
    {
        return new LinkedProviders(
            InjectedServices::make(ProviderLinkWorkflow::class, [$this->connection, $hasher, $this->clock]),
            $this->limits,
            $providers,
        );
    }
}

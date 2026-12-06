<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\SocialProviderView;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Accounts\Configuration\SocialSignupConfiguration;
use Calendify\Core\Module\Accounts\Registration\RegistrationIdentityPolicy;
use Calendify\Core\Shared\Security\SecurityLimits;
use Psr\Clock\ClockInterface;

/** Current Core registration admission, outside the retryable account transaction.
 * Typed public metadata/configuration and challenge/identity values compose the same admission boundary.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SocialSignup
{
    public function __construct(
        private SocialSignupWorkflow $workflow,
        private RegistrationIdentityPolicy $identities,
        private SecurityLimits $limits,
        private ClockInterface $clock,
        private bool $enabled,
        private SocialSignupConfiguration $configuration,
        private ?CaptchaInterface $captcha = null,
    ) {}

    public function describe(string $key, string $type): SocialProviderView
    {
        $policy = $this->identities->requiresVerifiedContact() ? 'require_verified'
            : $this->configuration->emailPolicyFor($key)->value;
        $enabled = $this->enabled && $this->workflow->registrationAvailable();

        return new SocialProviderView(
            $key, $type, $enabled, $policy,
            $enabled && ($this->captcha?->required(CaptchaPurpose::Registration) ?? false),
        );
    }

    public function admit(?CaptchaAnswer $answer, ClientAddress $address): bool
    {
        if (null === $answer || !$this->enabled || !$this->workflow->registrationAvailable()
            || !$this->captcha?->required(CaptchaPurpose::Registration)) {
            return false;
        }
        $this->captcha->verify(CaptchaPurpose::Registration, $answer, $address);

        return true;
    }

    public function create(ProviderIdentity $identity, bool $admitted, ClientAddress $address): AuthenticatedAccount
    {
        if (!$this->enabled || !$this->workflow->registrationAvailable()) {
            throw new OperationFailed('registration.disabled');
        }
        $evidence = $identity->emailEvidence();
        $target = true === $evidence?->verified() && null !== $evidence->address()
            ? $this->identities->emailKey($evidence->address())
            : "social:\0" . $identity->provider . "\0" . $identity->subject();
        $this->limits->registration($address, $target);
        if ($this->captcha?->required(CaptchaPurpose::Registration) && !$admitted) {
            throw new OperationFailed(
                'captcha.invalid_or_expired',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'captcha.invalid_or_expired',
            );
        }

        return $this->workflow->create($identity, $this->clock->now());
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\SocialProviderView;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialBrowserProvider;
use Calendify\Core\Integration\Contract\IdentityAccess\SocialSignupBrowserProvider;
use Calendify\Core\Shared\Security\SecurityLimits;
use DomainException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Core-owned signin/signup admission. Registered server adapters supply proof, never an HTTP subject/email.
 * This boundary composes the concrete current workflow, quota, optional challenge and protected transport contracts.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SocialAuthentication implements SocialAuthenticationInterface
{
    private SocialProviders $providers;

    /** @param iterable<SocialBrowserProvider> $providers */
    public function __construct(
        private SocialLoginWorkflow $workflow,
        private SecurityLimits $limits,
        private ClockInterface $clock,
        iterable $providers,
        private ?SocialSignup $signup = null,
    ) {
        $this->providers = new SocialProviders($providers);
    }

    public function configured(): array
    {
        return $this->workflow->loginAvailable() ? $this->providers->keys() : [];
    }

    public function providers(): array
    {
        if (!$this->workflow->loginAvailable()) {
            return [];
        }
        $views = [];
        foreach ($this->providers->all() as $key => $provider) {
            $views[] = $this->signup?->describe($key, $provider->type())
                ?? new SocialProviderView($key, $provider->type());
        }

        return $views;
    }

    public function flow(string $provider): SocialFlow
    {
        $authorization = $this->provider($provider)->pendingAuthorization();

        return $authorization->reauthentication() && '' !== $authorization->accountIntent()
            ? $this->workflow->accountFlow($authorization->accountIntent()) : SocialFlow::Signin;
    }

    private function provider(string $key): SocialBrowserProvider
    {
        return $this->providers->get($key);
    }

    public function begin(string $provider, ClientAddress $address, ?CaptchaAnswer $captcha = null): string
    {
        $configured = $this->provider($provider);
        $this->workflow->assertLoginAvailable();
        $this->limits->socialStart($address);

        $admitted = $this->signup?->admit($captcha, $address) ?? false;
        $state = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        if ($admitted) {
            if (!$configured instanceof SocialSignupBrowserProvider) {
                throw new OperationFailed(
                    'social.signup_admission_unavailable',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }

            return $configured->authorizationForSignup($state)->url();
        }

        return $configured->authorization($state)->url();
    }

    public function complete(
        string $provider,
        #[SensitiveParameter] string $code,
        ClientAddress $address,
    ): AuthenticatedAccount {
        $this->workflow->assertLoginAvailable();
        try {
            $this->limits->loginAddress($address);
            $configured = $this->provider($provider);
            $authorization = $configured->pendingAuthorization();
            if ($authorization->reauthentication() || '' !== $authorization->accountIntent()) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $identity = $configured->identity($code, $authorization);
            if ($identity->provider !== $provider) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $candidate = $this->workflow->candidate($identity);
            $key = null === $candidate ? 'missing-social:' . hash('sha256', $provider . "\0" . $identity->subject())
                : 'account:' . bin2hex((string) $candidate['public_uuid']);
            $this->limits->loginAccount($key);
            $account = null === $candidate
                ? ($this->signup ?? throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                ))->create($identity, $authorization->signupAdmitted(), $address)
                : $this->workflow->complete($identity, $candidate, $this->clock->now());
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited', $this->clock->now());
            throw $failure;
        } catch (DomainException $failure) {
            $this->workflow->failed(
                match ($failure->getMessage()) {
                    'authentication.blocked' => 'blocked',
                    'authentication.not_active' => 'not_active',
                    default => 'invalid',
                },
                $this->clock->now(),
            );
            throw $failure;
        }
        $this->limits->loginSucceeded($key);

        return $account;
    }
}

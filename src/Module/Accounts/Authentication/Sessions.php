<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\SocialAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\SocialNativeSessionsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Shared\Security\SecurityLimits;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;

/** Shared password, refresh and logout operations. Browser adapters do not query action rows.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Sessions implements SocialNativeSessionsInterface
{
    public function __construct(
        private Login $login,
        private SessionWorkflow $workflow,
        private SecurityLimits $limits,
        private ?SocialAuthenticationInterface $social = null,
    ) {}

    public function password(
        #[SensitiveParameter] string $identifier,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
    ): SessionAuthentication {
        return $this->workflow->begin($this->login->password($identifier, $password, $address));
    }

    public function socialProviders(): array
    {
        return $this->social?->providers() ?? [];
    }

    public function socialFlow(string $provider): SocialFlow
    {
        return ($this->social ?? throw new OperationFailed(
            'social.not_enabled',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        ))->flow($provider);
    }

    public function socialBegin(string $provider, ClientAddress $address, ?CaptchaAnswer $captcha = null): string
    {
        return ($this->social ?? throw new OperationFailed(
            'social.not_enabled',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        ))->begin($provider, $address, $captcha);
    }

    public function socialComplete(
        string $provider,
        #[SensitiveParameter] string $code,
        ClientAddress $address,
    ): SessionAuthentication {
        $actor = ($this->social ?? throw new OperationFailed(
            'social.not_enabled',
            failureKind: FailureKind::Authentication,
            failureCode: 'authentication.invalid',
        ))->complete($provider, $code, $address);

        return $this->workflow->begin($actor);
    }

    public function refresh(#[SensitiveParameter] string $wire, ClientAddress $address): SessionAuthentication
    {
        $this->workflow->assertReady();
        $token = $this->parse($wire);
        $selector = null === $token ? 'malformed' : (string) $token->selector;
        try {
            $this->limits->refresh($address, $selector);
            if (null === $token) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $result = $this->workflow->rotate($token);
        } catch (LimitExceeded $failure) {
            $this->workflow->failed('limited');
            throw $failure;
        } catch (InvalidArgumentException|DomainException) {
            $this->workflow->failed('invalid');
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $this->limits->refreshSucceeded($selector);

        return $result;
    }

    private function parse(#[SensitiveParameter] string $wire): ?RefreshToken
    {
        try {
            return RefreshToken::parse($wire);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function logout(AuthenticatedAccount $actor): void
    {
        $this->workflow->logout($actor);
    }
}

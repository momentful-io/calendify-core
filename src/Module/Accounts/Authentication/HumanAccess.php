<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Dto\ApiSession;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use Calendify\Core\Api\IdentityAccess\SocialHumanAccessInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use SensitiveParameter;

/** Issue and revoke human API sessions through a separate API-purpose lifecycle.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class HumanAccess implements SocialHumanAccessInterface
{
    public function __construct(
        private Sessions $sessions,
        private AccessJwt $jwt,
        private Accounts $accounts,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
    ) {}

    public function password(
        #[SensitiveParameter] string $identifier,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
    ): ApiSession {
        return $this->issue($this->sessions->password($identifier, $password, $address));
    }

    private function issue(SessionAuthentication $session): ApiSession
    {
        return new ApiSession(
            $session->actor,
            $this->jwt->issue($session->actor, $session->expiresAt),
            $session->refresh,
            $session->expiresAt,
        );
    }

    public function socialProviders(): array
    {
        return $this->sessions->socialProviders();
    }

    public function socialFlow(string $provider): SocialFlow
    {
        return $this->sessions->socialFlow($provider);
    }

    public function socialBegin(string $provider, ClientAddress $address, ?CaptchaAnswer $captcha = null): string
    {
        return $this->sessions->socialBegin($provider, $address, $captcha);
    }

    public function socialComplete(
        string $provider,
        #[SensitiveParameter] string $code,
        ClientAddress $address,
    ): ApiSession {
        return $this->issue($this->sessions->socialComplete($provider, $code, $address));
    }

    public function refresh(#[SensitiveParameter] string $wire, ClientAddress $address): ApiSession
    {
        return $this->issue($this->sessions->refresh($wire, $address));
    }

    public function logout(AuthenticatedAccount $actor): void
    {
        $this->requireHuman($actor);
        $this->sessions->logout($actor);
    }

    private function requireHuman(AuthenticatedAccount $actor): void
    {
        if (null === $actor->sessionFamily || null !== $actor->clientCredential) {
            $this->transactionManager->run(function (): never {
                $this->installationGuard->check();
                throw new AuthenticationDenied('authentication.session_required');
            });
        }
    }

    public function logoutEverywhere(AuthenticatedAccount $actor): void
    {
        $this->requireHuman($actor);
        $this->accounts->logoutEverywhere($actor);
    }
}

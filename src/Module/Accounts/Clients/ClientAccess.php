<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\ClientAccessInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\AccessToken;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Authentication\ClientJwt;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use DomainException;
use SensitiveParameter;

/** Core-owned exchange and current derived-token validation, shared by any delivery adapter.
 * @internal
 */
final readonly class ClientAccess implements ClientAccessInterface
{
    public function __construct(
        private ClientLogin $login,
        private ClientJwt $jwt,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
    ) {}

    public function exchange(#[SensitiveParameter] string $credential, ClientAddress $address): AccessToken
    {
        return $this->jwt->issue($this->login->authenticate($credential, $address));
    }

    public function authenticate(#[SensitiveParameter] string $token): AuthenticatedAccount
    {
        return $this->transactionManager->read(function () use ($token): AuthenticatedAccount {
            $this->installationGuard->check();
            try {
                $actor = $this->jwt->decode($token);
                $this->currentAccount->read($actor);
            } catch (DomainException) {
                throw new AuthenticationDenied('authentication.invalid');
            }

            return $actor;
        });
    }
}

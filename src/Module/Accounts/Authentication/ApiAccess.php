<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Host\ApiAuthenticationInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use DomainException;
use SensitiveParameter;

/** One cryptographically verified dispatch and current-authority check for either API bearer purpose.
 * @internal
 */
final readonly class ApiAccess implements ApiAuthenticationInterface
{
    public function __construct(
        private AccessJwt $jwt,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
    ) {}

    public function authenticate(#[SensitiveParameter] string $wire): AuthenticatedAccount
    {
        return $this->transactionManager->read(function () use ($wire): AuthenticatedAccount {
            $this->installationGuard->check();
            try {
                $actor = $this->jwt->decode($wire);
                $this->currentAccount->read($actor);
            } catch (DomainException) {
                throw new AuthenticationDenied('authentication.invalid');
            }

            return $actor;
        });
    }
}

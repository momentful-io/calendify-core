<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Host\GuardedSessionWritesInterface as NativeSessionWritesInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Integration\Contract\IdentityAccess\NativeSessionWriter;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;

/** Prevent a late host session write from escaping revocation or account erasure.
 * One no-retry transaction holds the current account/family shared guards through the port effect.
 *
 * @internal
 */
final readonly class NativeSessionWrites implements NativeSessionWritesInterface
{
    public function __construct(
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
    ) {}

    public function write(AuthenticatedAccount $actor, NativeSessionWriter $writer): void
    {
        $this->transactionManager->runOnce(function () use ($actor, $writer): void {
            $this->installationGuard->check();
            if (null === $actor->sessionFamily || null !== $actor->clientCredential) {
                throw new AuthenticationDenied();
            }
            $this->currentAccount->read($actor);
            $writer->write();
        });
    }
}

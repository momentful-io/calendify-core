<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\ErasureAdministrationInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Administration\AccountAdministration;
use Calendify\Core\Module\Privacy\Persistence\AccountCleanupQueries;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Psr\Clock\ClockInterface;

/** Post-restore inspection/actions and scheduled cleanup, sharing ordinary current Core policy.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ErasureAdministration implements ErasureAdministrationInterface
{
    public function __construct(
        private ClockInterface $clock,
        private ErasureLog $log,
        private AccountErasure $erasure,
        private TransactionManager $transactionManager,
        private AccountCleanupQueries $accountCleanupQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private AccountAdministration $accountAdministration,
    ) {}

    public function check(AuthenticatedAccount $administrator): array
    {
        return $this->transactionManager->read(function () use ($administrator): array {
            $this->authorize($administrator);
            $logged = $this->log->accounts($this->clock->now());
            $items = [];
            foreach (array_chunk(array_keys($logged), 500) as $accounts) {
                $rows = $this->accountCleanupQueries->restored($accounts);
                foreach ($rows as $row) {
                    $uuid = (string) Identity::fromBytes($row['public_uuid']);
                    $items[] = ['account' => $uuid, 'state' => $row['state'], 'erasedAt' => $logged[$uuid]];
                }
            }

            return $items;
        });
    }

    private function authorize(AuthenticatedAccount $administrator): void
    {
        $this->installationGuard->check();
        $current = $this->currentAccount->read($administrator);
        $this->actionAccess->require($current['authority'], CoreAction::RolesManage->value);
    }

    public function deactivate(AuthenticatedAccount $administrator, Identity $account): void
    {
        $this->authorized($administrator);
        $this->logged($account);
        $administration = $this->accountAdministration;
        $current = $administration->account($administrator, $account);
        if ('user' !== $current->kind) {
            throw new OperationFailed('erasure.restored_account_required');
        }
        $administration->state($administrator, $account, $current->version, false, 'erasure.post_restore_check');
    }

    private function authorized(AuthenticatedAccount $administrator): void
    {
        $this->transactionManager->read(fn() => $this->authorize($administrator));
    }

    private function logged(Identity $account): void
    {
        if (!isset($this->log->accounts($this->clock->now())[(string) $account])) {
            throw new OperationFailed('erasure.account_not_in_log');
        }
    }

    public function erase(AuthenticatedAccount $administrator, Identity $account): AccountErasureResult
    {
        return $this->erasure->eraseRestored($administrator, $account);
    }

    public function cleanup(AuthenticatedAccount $administrator, int $limit = 100): bool
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidInput('erasure.invalid_cleanup_limit');
        }
        $this->authorized($administrator);
        $queries = $this->accountCleanupQueries;
        foreach ($queries->pending($limit) as $account) {
            $this->erasure->cleanup($account, $limit);
        }

        return [] === $queries->pending(1);
    }

    public function pruneLog(AuthenticatedAccount $administrator): int
    {
        $this->authorized($administrator);

        return $this->log->prune($this->clock->now());
    }
}

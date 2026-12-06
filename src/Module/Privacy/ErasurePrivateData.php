<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\AdministrationQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureAccountQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureRunQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Doctrine\DBAL\Connection;
use LogicException;

/** Transaction-bound final SQL stage after current proof, account disabling and resource reconciliation.
 * The coordinator retains outstanding external cleanup in the same transaction and logs success after commit.
 * This internal stage is not exposed as an erasure API or a completion receipt.
 *
 * @internal
 */
final readonly class ErasurePrivateData
{
    public function __construct(
        private Connection $connection,
        private InstallationGuard $installationGuard,
        private ErasureAccountQueries $erasureAccountQueries,
        private Media\ErasureConfirmedRights $erasureConfirmedRights,
        private ErasureRunQueries $erasureRunQueries,
        private AdministrationQueries $administrationQueries,
    ) {}

    /** False means already absent, never a whole-erasure completion claim. Caller owns rollback. */
    public function remove(Identity $id): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $this->installationGuard->checkStorage();
        $queries = $this->erasureAccountQueries;
        $account = $queries->account($id);
        if (false === $account) {
            $this->erasureConfirmedRights->remove($id, null);

            return false;
        }
        $internal = $this->eligible($account);
        $this->erasureConfirmedRights->remove($id, $internal);
        if ($queries->originalWork($internal, $id)) {
            throw new OperationFailed('erasure.original_cleanup_required');
        }
        $runs = $this->erasureRunQueries;
        $runs->cleanupForAccount($internal);
        $queries->remove($internal);

        return true;
    }

    /** Current disabled-human/resource eligibility; caller holds the account and outer transaction.
     * @param array<string,mixed> $account
     */
    private function eligible(array $account): string
    {
        if ('user' !== $account['kind'] || 'erasing' !== $account['state']) {
            throw new OperationFailed('erasure.confirmed_disabled_account_required');
        }
        if (!$this->administrationQueries->hasAdministrator()) {
            throw new OperationFailed('roles.last_administrator');
        }
        $internal = (string) $account['id'];
        $queries = $this->erasureAccountQueries;
        if ($queries->owns($internal) || $queries->unresolved($internal)) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        if ($queries->uploadedOriginals($internal)) {
            throw new OperationFailed('erasure.original_cleanup_required');
        }

        return $internal;
    }
}

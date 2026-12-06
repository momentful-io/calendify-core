<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;

/** Integration identity persistence under the caller's operator transaction.
 * @internal
 */
final readonly class ServiceAccountWorkflow
{
    public function __construct(
        private OperationLog $operationLog,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private AccountQueries $accountQueries,
    ) {}

    public function create(AuthenticatedAccount $operator, string $username, DateTimeImmutable $now): Identity
    {
        $this->installationGuard->check();
        $actor = $this->currentAccount->lock($operator);
        $this->actionAccess->require($actor['authority'], CoreAction::RolesManage->value);
        $id = Identity::create();
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $this->accountQueries->insertServiceAccount($id, $username, $now);
        $this->operationLog->record('account.service_create', 'success', $now, $actor['authority'], $id);

        return $id;
    }
}

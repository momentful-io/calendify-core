<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Administration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;
use Calendify\Core\Api\IdentityAccess\RoleDefinitionsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AdministrationQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;

/** Explicit configurable permissions, not a premium feature or wildcard policy.
 * Type count reflects one visible role/security transaction boundary.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class RoleDefinitions implements RoleDefinitionsInterface
{
    public function __construct(
        private TransactionManager $transactionManager,
        private AdministrationQueries $administrationQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
    ) {}

    public function get(AuthenticatedAccount $actor, Identity $id): RoleDefinition
    {
        return $this->transactionManager->read(function () use ($actor, $id): RoleDefinition {
            $this->operator($actor);

            return $this->view($id);
        });
    }

    /** @return array<string,mixed> */
    private function operator(AuthenticatedAccount $actor): array
    {
        $this->installationGuard->check();
        $account = $this->currentAccount->read($actor);
        $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);

        return $account;
    }

    private function view(Identity $id): RoleDefinition
    {
        $store = $this->administrationQueries;
        $row = $store->role($id) ?: throw new OperationFailed('roles.not_found');
        $permissions = $store->permissions((string) $row['role_key']);
        if (\count($permissions) > 128) {
            throw new OperationFailed('roles.unsupported_permissions');
        }

        return new RoleDefinition(
            $id,
            (string) $row['role_key'],
            (string) $row['label'],
            (string) $row['version'],
            $permissions,
        );
    }

    public function page(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 25): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('roles.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $after, $limit): array {
            $this->operator($actor);
            $rows = $this->administrationQueries->roles($after, $limit);
            $more = \count($rows) > $limit;
            $items = array_map(
                fn(array $row): RoleDefinition => $this->view(Identity::fromBytes((string) $row['public_uuid'])),
                \array_slice($rows, 0, $limit),
            );
            $last = end($items);

            return ['items' => $items, 'next' => $more && false !== $last ? $last->id : null];
        });
    }
}

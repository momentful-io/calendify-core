<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Administration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\RoleAssignmentsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Psr\Clock\ClockInterface;

/** Grant and revoke configured roles under current administrator authority. Role definitions come from installation configuration.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class RoleAssignments implements RoleAssignmentsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private SecurityQueries $securityQueries,
        private RoleGrantWorkflow $roleGrantWorkflow,
        private OwnershipQueries $ownershipQueries,
        private OperationLog $operationLog,
    ) {}

    /** @return array{id: Identity, version: string} Current reference for an explicitly managed assignment */
    public function named(AuthenticatedAccount $actor, string $key): array
    {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $key)) {
            throw new InvalidInput('roles.invalid_key');
        }

        return $this->transactionManager->run(function () use ($actor, $key): array {
            $this->installationGuard->check();
            $account = $this->currentAccount->read($actor);
            $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
            $role = $this->securityQueries->namedRole($key);
            if (false === $role) {
                throw new OperationFailed('roles.not_found');
            }

            return ['id' => Identity::fromBytes((string) $role['public_uuid']), 'version' => (string) $role['version']];
        });
    }

    public function assign(
        AuthenticatedAccount $actor,
        Identity $target,
        Identity $role,
        string $expectedRoleVersion,
        RoleScope $scope,
    ): Identity {
        return $this->transactionManager->run(
            function () use ($actor, $target, $role, $expectedRoleVersion, $scope): Identity {
                $this->installationGuard->check();
                $accounts = $this->currentAccount->lockPair($actor, $target);
                $this->actionAccess->require($accounts['actor']['authority'], CoreAction::RolesManage->value);

                $id = $this->roleGrantWorkflow->assign(
                    $accounts['actor']['authority'],
                    (string) $accounts['target']['id'],
                    $role,
                    $expectedRoleVersion,
                    $scope,
                    $this->clock->now(),
                );
                if ($this->ownershipQueries->independentGrant($id)) {
                    $this->operationLog->record(
                        'ownership.grant_independent',
                        'success',
                        $this->clock->now(),
                        $accounts['actor']['authority'],
                        $id,
                    );
                }

                return $id;
            },
        );
    }

    public function revoke(AuthenticatedAccount $actor, Identity $assignment): void
    {
        $this->transactionManager->run(function () use ($actor, $assignment): void {
            $this->installationGuard->check();
            $store = $this->roleGrantWorkflow;
            $target = $store->target($assignment);
            $accounts = $this->currentAccount->lockPair($actor, $target ?? $actor->id);
            $this->actionAccess->require($accounts['actor']['authority'], CoreAction::RolesManage->value);
            if (null !== $target) {
                $store->revoke(
                    $accounts['actor']['authority'],
                    (string) $accounts['target']['id'],
                    $assignment,
                    $this->clock->now(),
                );
            }
        });
    }
}

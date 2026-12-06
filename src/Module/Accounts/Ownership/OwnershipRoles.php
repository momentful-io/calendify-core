<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRolePage;
use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Bounded current role choices for human consent, independently scoped from ownership facts.
 * Public DTOs and the shared current-authority boundary keep these choices within Core.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class OwnershipRoles
{
    public function __construct(
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private OwnershipQueries $ownershipQueries,
        private OwnershipAccess $ownershipAccess,
    ) {}

    public function page(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        ?Identity $after,
        int $limit,
    ): OwnershipRolePage {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('ownership.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $target, $after, $limit): OwnershipRolePage {
            $this->installationGuard->check();
            $current = $this->currentAccount->read($actor);
            $access = $this->ownershipAccess;
            $access->human($current);
            $store = $this->ownershipQueries;
            $resource = $store->target($target, write: false);
            $access->shareable($target, $resource);
            $scope = $store->scope($target, (string) $resource['id'], write: false)
                ?: throw new AuthorizationDenied(
                    $current['authority'], 'ownership.manage', $target->id, 'resource.not_found',
                );
            $access->owner($current, $target, $resource, $scope);
            if (!\in_array($target->kind, ['publisher', 'publication'], true)) {
                return new OwnershipRolePage([], null);
            }
            $rows = $store->heldRoles(
                (string) $current['id'],
                (string) $resource['publisher_id'],
                'publication' === $target->kind ? (string) $resource['id'] : null,
                $after,
                $limit,
            );
            $items = [];
            foreach (\array_slice($rows, 0, $limit) as $row) {
                $items[] = $this->view($row);
            }
            $last = end($items);

            return new OwnershipRolePage($items, \count($rows) > $limit && false !== $last ? $last->id : null);
        });
    }

    /** @param array<string,mixed> $row */
    private function view(array $row): RoleDefinition
    {
        $permissions = $this->ownershipQueries->roleActions((string) $row['role_key']);
        if (\count($permissions) > 256) {
            throw new OperationFailed('ownership.role_limit');
        }

        return new RoleDefinition(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['role_key'],
            (string) $row['label'],
            (string) $row['version'],
            $permissions,
        );
    }
}

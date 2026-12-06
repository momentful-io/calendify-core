<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Genuine current ownership and current editorial authority are independent requirements.
 * @internal
 */
final readonly class OwnershipAccess
{
    public function __construct(
        private TypeRegistry $types,
        private OwnershipQueries $ownershipQueries,
        private ActionAccess $actionAccess,
    ) {}

    /** @param array<string,mixed> $account */
    public function human(array $account): void
    {
        if ('user' !== $account['kind'] || null !== $account['authority']->client) {
            throw new AuthorizationDenied($account['authority'], 'ownership.manage');
        }
    }

    /** Only managed accounts may share or transfer their publishing identity.
     * @param array<string,mixed> $resource
     */
    public function shareable(OwnershipTarget $target, array $resource): void
    {
        if ('publisher' === $target->kind && 'managed' !== $resource['kind']) {
            throw new OperationFailed('ownership.managed_account_required');
        }
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $resource
     * @param array<string,mixed> $scope
     */
    public function owner(
        array $account,
        OwnershipTarget $target,
        array $resource,
        array $scope,
        bool $direct = false,
    ): void {
        $store = $this->ownershipQueries;
        $owned = $store->member((string) $scope['id'], (string) $account['id']);
        if (!$direct && null !== $resource['publisher_id']) {
            $owned = $owned || $store->publisherOwner((string) $resource['publisher_id'], (string) $account['id']);
        }
        if ('1' !== (string) $scope['resolved'] || !$owned) {
            throw new AuthorizationDenied($account['authority'], 'ownership.manage', $target->id, 'resource.not_found');
        }
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $resource
     */
    public function manage(array $account, OwnershipTarget $target, array $resource): void
    {
        $actions = $this->actionAccess;
        if ('publisher' === $target->kind) {
            $actions->require($account['authority'], CoreAction::PublisherManage->value, (string) $resource['id']);
        } elseif ('publication' === $target->kind) {
            $actions->require(
                $account['authority'],
                $this->types->definition((string) $resource['type_key'])->manageAction,
                (string) $resource['publisher_id'],
                (string) $resource['id'],
            );
        } elseif ('media' === $target->kind) {
            if ('ready' !== $resource['state']) {
                throw new OperationFailed('media.original_not_ready');
            }
            if (null !== $resource['publisher_id']) {
                $store = $this->ownershipQueries;
                $scope = $store->scope($target, (string) $resource['id']);
                if (false === $scope || !$store->member((string) $scope['id'], (string) $account['id'])) {
                    $actions->require($account['authority'], CoreAction::MediaManage->value, (string) $resource['publisher_id']);
                }
            }
        }
    }

    /** @param array<string,mixed> $resource
     * @return array<string,mixed>|false
     */
    public function role(
        ?OwnershipRole $role,
        OwnershipTarget $target,
        array $resource,
        AccountAuthority $authority,
        bool $operator = false,
    ): array|false {
        if (null === $role) {
            return false;
        }
        if (!\in_array($target->kind, ['publisher', 'publication'], true)) {
            throw new InvalidInput('ownership.role_scope_invalid');
        }
        $store = $this->ownershipQueries;
        $definition = $store->role($role);
        if (false === $definition || (string) $definition['version'] !== $role->version) {
            throw new OperationFailed('roles.definition_conflict');
        }
        if (!$operator) {
            $this->delegate($store->roleActions((string) $definition['role_key']), $target, $resource, $authority);
        }

        return $definition;
    }

    /** @param list<string> $actions
     * @param array<string,mixed> $resource
     */
    private function delegate(
        array $actions,
        OwnershipTarget $target,
        array $resource,
        AccountAuthority $authority,
    ): void {
        if (\count($actions) > 256) {
            throw new OperationFailed('ownership.role_limit');
        }
        foreach ($actions as $action) {
            $this->actionAccess->require(
                $authority,
                $action,
                (string) $resource['publisher_id'],
                'publication' === $target->kind ? (string) $resource['id'] : null,
            );
        }
    }
}

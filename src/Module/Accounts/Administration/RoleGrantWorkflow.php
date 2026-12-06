<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Administration;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;

/**
 * @internal
 */
final readonly class RoleGrantWorkflow
{
    public function __construct(private OperationLog $operationLog, private SecurityQueries $securityQueries) {}

    public function assign(
        AccountAuthority $actor,
        string $target,
        Identity $role,
        string $expectedRoleVersion,
        RoleScope $scope,
        DateTimeImmutable $now,
    ): Identity {
        $definition = $this->securityQueries->roleDefinition($role);
        if (false === $definition || (string) $definition['version'] !== $expectedRoleVersion) {
            throw new OperationFailed('roles.definition_conflict');
        }
        $scopeId = $this->scopeId($scope);
        $key = 'global' === $scope->kind ? 'global' : $scope->kind . ':' . $scopeId;
        $existing = $this->securityQueries->existingRoleAssignment($target, $definition, $key);
        if (false !== $existing) {
            return Identity::fromBytes((string) $existing);
        }
        $id = Identity::create();
        $this->securityQueries->insertRoleAssignment($id, $target, $definition, $scope, $scopeId, $key);
        $this->changed($target, $scope->kind, $scopeId);
        $this->operationLog->record('roles.assign', 'success', $now, $actor, $id);

        return $id;
    }

    private function scopeId(RoleScope $scope): ?string
    {
        if (null === $scope->id) {
            return null;
        }
        $id = $this->securityQueries->roleScopeId($scope->kind, $scope->id);
        if (false === $id) {
            throw new OperationFailed('roles.scope_missing');
        }

        return (string) $id;
    }

    private function changed(string $target, string $kind, ?string $scope): void
    {
        $this->securityQueries->advanceAccountAuthority($target);
        if ('publisher' === $kind) {
            $this->securityQueries->advancePublisherRoles($scope);
        } elseif ('publication' === $kind) {
            $this->securityQueries->advancePublicationRoles($scope);
        }
    }

    public function target(Identity $assignment): ?Identity
    {
        $uuid = $this->securityQueries->assignmentAccount($assignment);

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    public function revoke(AccountAuthority $actor, string $target, Identity $id, DateTimeImmutable $now): void
    {
        $row = $this->securityQueries->lockRoleAssignment($id, $target);
        if (false === $row) {
            return;
        }
        $this->securityQueries->lockRoleDefinition($row);
        $kind = null !== $row['publisher_id']
            ? 'publisher'
            : (null !== $row['publication_id'] ? 'publication' : 'global');
        $scope = $row['publisher_id'] ?? $row['publication_id'];
        $this->securityQueries->deleteRoleAssignment($row);
        $this->changed($target, $kind, null === $scope ? null : (string) $scope);
        $this->operationLog->record('roles.revoke', 'success', $now, $actor, $id);
    }
}

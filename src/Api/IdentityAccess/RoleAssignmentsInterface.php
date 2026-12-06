<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface RoleAssignmentsInterface
{
    /** @return array{id: Identity, version: string} Current reference for an explicitly managed assignment */
    public function named(Value\Authority\AuthenticatedAccount $actor, string $key): array;

    public function assign(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $target,
        Identity $role,
        string $expectedRoleVersion,
        Value\Authority\RoleScope $scope,
    ): Identity;

    public function revoke(Value\Authority\AuthenticatedAccount $actor, Identity $assignment): void;
}

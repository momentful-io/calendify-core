<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeImmutable;
use DateTimeZone;

/** Private ownership offer projection after current party admission.
 * @internal
 */
final readonly class OwnershipPresentation
{
    public function __construct(private OwnershipQueries $ownershipQueries) {}

    /** @param array<string,mixed> $row */
    public function party(array $row, AccountAuthority $account): void
    {
        if (!\in_array($account->id, [(string) $row['proposer_id'], (string) $row['recipient_id']], true)) {
            throw new AuthorizationDenied(
                $account,
                'ownership.offer',
                Identity::fromBytes((string) $row['public_uuid']),
                'resource.not_found',
            );
        }
    }

    /** @param array<string,mixed> $row */
    public function view(array $row): OwnershipOffer
    {
        $role = null === $row['role_id']
            ? null
            : new OwnershipRole(
                Identity::fromBytes((string) $row['role_uuid']),
                (string) $row['role_version'],
            );
        $grant = $this->grant($role);

        return new OwnershipOffer(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['version'],
            (string) $row['state'],
            $this->ownershipQueries->scopeTarget($row),
            Identity::fromBytes((string) $row['proposer_uuid']),
            Identity::fromBytes((string) $row['recipient_uuid']),
            (string) $row['mode'],
            (string) $row['ownership_version'],
            (string) $row['resource_version'],
            $role,
            new DateTimeImmutable((string) $row['expires_at'], new DateTimeZone('UTC')),
            $grant,
            null === $role || null !== $grant,
        );
    }

    private function grant(?OwnershipRole $role): ?RoleDefinition
    {
        $store = $this->ownershipQueries;
        $row = $store->role($role);
        if (false === $row || null === $role || (string) $row['version'] !== $role->version) {
            return null;
        }
        $actions = $store->roleActions((string) $row['role_key']);
        if (\count($actions) > 256) {
            throw new OperationFailed('ownership.role_limit');
        }

        return new RoleDefinition(
            $role->id, (string) $row['role_key'], (string) $row['label'], $role->version, $actions,
        );
    }
}

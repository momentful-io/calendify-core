<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Access\Persistence\ConfiguredRoles;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Ownership SQL only; application policy and transaction coordination stay in Core.
 * @internal
 * SQL for ownership scopes, members, role grants and transfer offers.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class OwnershipQueries
{
    public function __construct(private Connection $connection, private RoleRules $roleRules) {}

    /** @return array<string,mixed> */
    public function target(OwnershipTarget $target, bool $write = true): array
    {
        $publisher = match ($target->kind) {
            'publisher' => 'id',
            'publication', 'media' => 'publisher_id',
            default => 'NULL',
        };
        $state = match ($target->kind) {
            'publisher' => ',kind',
            'media' => ',state',
            'publication' => ',type_key',
            default => '',
        };

        return $this->connection->fetchAssociative(
            'SELECT id,version,' . $publisher . ' publisher_id' . $state . ' FROM ' . $target->table()
            . ' WHERE public_uuid=?' . ($write ? ' FOR UPDATE' : ReaderConnection::shareLock($this->connection)),
            [$target->id->bytes()],
            [ParameterType::BINARY],
        )
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
    }

    /** @return array<string,mixed>|false */
    public function scope(OwnershipTarget $target, string $internal, bool $write = true): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT * FROM ' . Tables::OWNERSHIP_SCOPE . ' WHERE ') . $target->column() . '=? ' . ($write
                ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$internal],
        );
    }

    public function createScope(OwnershipTarget $target, string $internal, bool $resolved): string
    {
        $this->connection->insert(
            Tables::OWNERSHIP_SCOPE,
            [$target->column() => $internal, 'resolved' => (int) $resolved],
        );

        // The unique target survives intervening SQL statements on both engines.
        return (string) $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::OWNERSHIP_SCOPE . ' WHERE ') . $target->column() . '=? FOR UPDATE',
            [$internal],
        );
    }

    public function member(string $scope, string $account): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT account_id FROM ' . Tables::OWNERSHIP_MEMBER . ' WHERE scope_id=? AND account_id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$scope, $account],
        );
    }

    public function publisherOwner(string $publisher, string $account): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT m.account_id FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=? AND s.resolved=1 AND m.account_id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$publisher, $account],
        );
    }

    public function otherOwner(string $scope, ?string $account): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT account_id FROM ' . Tables::OWNERSHIP_MEMBER . ' WHERE scope_id=?') . (null === $account ? ''
                : ' AND account_id<>?') . ' LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
            null === $account ? [$scope] : [$scope, $account],
        );
    }

    public function publisherHasOwner(string $publisher): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT m.account_id FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=? AND s.resolved=1 LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$publisher],
        );
    }

    public function publisherHasOtherOwner(string $publisher, ?string $excludedAccount): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT m.account_id FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=? AND s.resolved=1') . (null === $excludedAccount ? ''
                : ' AND m.account_id<>?') . ' LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
            null === $excludedAccount ? [$publisher] : [$publisher, $excludedAccount],
        );
    }

    public function addOwner(string $scope, string $account, ?Identity $grant = null): void
    {
        $this->connection->insert(Tables::OWNERSHIP_MEMBER, ['scope_id' => $scope, 'account_id' => $account]);
        if (null !== $grant) {
            $this->addGrant($scope, $account, $grant);
        }
    }

    public function addGrant(string $scope, string $account, Identity $grant): void
    {
        $internal = $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ROLE_ASSIGNMENT . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$grant->bytes(), $account],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if (false === $internal) {
            throw new LogicException('ownership.grant_missing');
        }
        $this->connection->insert(
            Tables::OWNERSHIP_GRANT,
            ['scope_id' => $scope, 'account_id' => $account, 'grant_id' => $internal],
        );
    }

    /** @return list<array<string,mixed>> */
    public function owners(string $scope): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT a.public_uuid FROM ' . Tables::OWNERSHIP_MEMBER . ' m JOIN ' . Tables::ACCOUNT
                . ' a ON a.id=m.account_id WHERE m.scope_id=? ORDER BY a.public_uuid LIMIT 101 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$scope],
        );
    }

    /** @return list<Identity> */
    public function removeOwner(string $scope, string $account): array
    {
        $grants = $this->connection->fetchFirstColumn(
            'SELECT r.public_uuid FROM ' . Tables::OWNERSHIP_GRANT . ' g JOIN ' . Tables::ROLE_ASSIGNMENT
            . ' r ON r.id=g.grant_id WHERE g.scope_id=? AND g.account_id=? ORDER BY r.id FOR UPDATE',
            [$scope, $account],
        );
        $this->connection->delete(Tables::OWNERSHIP_MEMBER, ['scope_id' => $scope, 'account_id' => $account]);

        return array_map(static fn(mixed $uuid): Identity => Identity::fromBytes((string) $uuid), $grants);
    }

    /** An explicit independent administrative assignment detaches ownership-only provenance. */
    public function independentGrant(Identity $grant): bool
    {
        $row = $this->connection->fetchAssociative(
            'SELECT g.grant_id,g.scope_id FROM ' . Tables::OWNERSHIP_GRANT . ' g JOIN ' . Tables::ROLE_ASSIGNMENT
            . ' r ON r.id=g.grant_id WHERE r.public_uuid=? FOR UPDATE',
            [$grant->bytes()],
            [ParameterType::BINARY],
        );
        if (false !== $row) {
            $this->connection->executeStatement(
                'UPDATE ' . Tables::OWNERSHIP_SCOPE . ' SET version=version+1 WHERE id=?',
                [$row['scope_id']],
            );
            $this->connection->delete(Tables::OWNERSHIP_GRANT, ['grant_id' => $row['grant_id']]);

            return true;
        }

        return false;
    }

    public function advance(string $scope): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::OWNERSHIP_SCOPE . ' SET resolved=1,version=version+1 WHERE id=?',
            [$scope],
        );
    }

    /** @return array<string,mixed>|false */
    public function role(?OwnershipRole $role): array|false
    {
        return ConfiguredRoles::project(
            $this->roleRules,
            null === $role
                ? false
                : $this->connection->fetchAssociative(
                    ('SELECT id,public_uuid,role_key,label FROM ' . Tables::ROLE . ' WHERE public_uuid=? ')
                    . ReaderConnection::shareLock($this->connection) . '',
                    [$role->id->bytes()],
                    [ParameterType::BINARY],
                ),
        );
    }

    public function assignment(string $account, string $role, string $key): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ROLE_ASSIGNMENT
            . ' WHERE account_id=? AND role_id=? AND scope_key=? FOR UPDATE',
            [$account, $role, $key],
        );
    }

    /** @return list<string> */
    public function roleActions(string $role): array
    {
        return $this->roleRules->permissions($role);
    }

    /** @return list<array<string,mixed>> */
    public function heldRoles(
        string $account,
        ?string $publisher,
        ?string $publication,
        ?Identity $after,
        int $limit,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT r.id,r.public_uuid,r.role_key,r.label FROM ' . Tables::ROLE . ' r
            WHERE CAST(r.role_key AS BINARY) IN (?) AND r.public_uuid>? AND EXISTS (SELECT 1 FROM '
                . Tables::ROLE_ASSIGNMENT . ' a WHERE a.role_id=r.id AND a.account_id=?
                AND (a.scope_key=\'global\' OR a.publisher_id=? OR a.publication_id=?))
            ORDER BY r.public_uuid LIMIT ') . ($limit + 1) . ' ' . ReaderConnection::shareLock($this->connection) . '',
            [$this->roleRules->keys(), $after?->bytes() ?? str_repeat("\0", 16), $account, $publisher, $publication],
            [
                ArrayParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
            ],
        );
        $roles = [];
        foreach ($rows as $row) {
            $role = ConfiguredRoles::project($this->roleRules, $row);
            if (false !== $role) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /** @param array<string,mixed> $scope
     * @param array<string,mixed> $proposer
     * @param array<string,mixed>|false $role
     */
    public function insertOffer(
        Identity $id,
        array $scope,
        array $proposer,
        string $recipient,
        string $mode,
        string $resourceVersion,
        array|false $role,
        DateTimeImmutable $expires,
    ): void {
        $this->connection->insert(Tables::OWNERSHIP_OFFER, [
            'public_uuid' => $id->bytes(),
            'scope_id' => $scope['id'],
            'proposer_id' => $proposer['id'],
            'recipient_id' => $recipient,
            'proposer_security_version' => $proposer['security_version'],
            'mode' => $mode,
            'ownership_version' => $scope['version'],
            'resource_version' => $resourceVersion,
            'role_id' => false === $role ? null : $role['id'],
            'role_version' => false === $role ? null : $role['version'],
            'expires_at' => $expires->format('Y-m-d H:i:s.u'),
        ], ['public_uuid' => ParameterType::BINARY]);
    }

    public function pendingCount(string $account, DateTimeImmutable $now): int
    {
        return (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::OWNERSHIP_OFFER
                . ' WHERE (proposer_id=? OR recipient_id=?) AND state=\'pending\' AND expires_at>? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account, $account, $now->format('Y-m-d H:i:s.u')],
        );
    }

    /** Nonlocking candidate only; current account and locked offer are checked before any mutation.
     * @return array<string,mixed>|false
     */
    public function offer(Identity $id, bool $lock = true): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT o.*,p.public_uuid proposer_uuid,r.public_uuid recipient_uuid,d.public_uuid role_uuid,
            s.publisher_id,s.publication_id,s.media_asset_id,s.collection_run_id FROM ' . Tables::OWNERSHIP_OFFER
                . ' o JOIN ' . Tables::ACCOUNT . ' p ON p.id=o.proposer_id
            JOIN ' . Tables::ACCOUNT . ' r ON r.id=o.recipient_id JOIN ' . Tables::OWNERSHIP_SCOPE
                . ' s ON s.id=o.scope_id LEFT JOIN ' . Tables::ROLE . ' d ON d.id=o.role_id
            WHERE o.public_uuid=?') . ($lock ? ' FOR UPDATE' : ''),
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @return list<mixed> */
    public function offers(string $account, ?Identity $after, int $limit): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT public_uuid FROM ' . Tables::OWNERSHIP_OFFER
                . ' WHERE (proposer_id=? OR recipient_id=?) AND public_uuid>? ORDER BY public_uuid LIMIT ') . ($limit
                + 1),
            [$account, $account, $after?->bytes() ?? str_repeat("\0", 16)],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @param array<string,mixed> $scope */
    public function scopeTarget(array $scope): OwnershipTarget
    {
        foreach (
            [
                'publisher' => [Tables::ACCOUNT, 'publisher_id'],
                'publication' => [Tables::PUBLICATION, 'publication_id'],
                'media' => [Tables::MEDIA_ASSET, 'media_asset_id'],
                'run' => [Tables::COLLECTION_RUN, 'collection_run_id'],
            ] as $kind => [$table, $column]
        ) {
            if (null !== $scope[$column]) {
                $uuid = $this->connection->fetchOne(
                    'SELECT public_uuid FROM ' . $table . ' WHERE id=? ' . ReaderConnection::shareLock(
                        $this->connection,
                    ) . '',
                    [$scope[$column]],
                );

                return new OwnershipTarget($kind, Identity::fromBytes((string) $uuid));
            }
        }
        throw new LogicException('ownership.scope_missing');
    }

    public function finishOffer(string $internal, string $state): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::OWNERSHIP_OFFER . ' SET state=?,version=version+1 WHERE id=?',
            [$state, $internal],
        );
    }
}

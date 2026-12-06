<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Access\Persistence\ConfiguredRoles;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Restricted account/role metadata. Callers own current authority and transactions.
 * @internal
 */
final readonly class AdministrationQueries
{
    public function __construct(private Connection $connection, private RoleRules $roleRules) {}

    /** @return array<string,mixed>|false */
    public function account(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,public_uuid,username,kind,state,version,activated_at FROM ' . Tables::ACCOUNT
                . ' WHERE public_uuid=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /** @return list<array<string,mixed>> */
    public function accounts(?Identity $after, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT public_uuid,username,kind,state,version FROM ' . Tables::ACCOUNT
                . ' WHERE public_uuid>? ORDER BY public_uuid LIMIT ') . ($limit + 1) . ' '
            . ReaderConnection::shareLock($this->connection) . '',
            [$after?->bytes() ?? str_repeat("\0", 16)],
            [ParameterType::BINARY],
        );
    }

    public function state(Identity $id, string $state, DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT
            . ' SET state=?,version=version+1,security_version=security_version+1 WHERE public_uuid=?',
            [$state, $id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT_ACTION . ' x JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=x.account_id SET x.revoked_at=? WHERE a.public_uuid=? AND x.revoked_at IS NULL AND x.consumed_at IS NULL',
            [$now->format('Y-m-d H:i:s.u'), $id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return array<string,mixed>|false */
    public function role(Identity $id, bool $write = false): array|false
    {
        return ConfiguredRoles::project(
            $this->roleRules,
            $this->connection->fetchAssociative(
                ('SELECT id,public_uuid,role_key,label FROM ' . Tables::ROLE . ' WHERE public_uuid=? ') . ($write
                    ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . ''),
                [$id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /** @return list<array<string,mixed>> */
    public function roles(?Identity $after, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT public_uuid FROM ' . Tables::ROLE
                . ' WHERE CAST(role_key AS BINARY) IN (?) AND public_uuid>? ORDER BY public_uuid LIMIT ') . ($limit + 1)
            . ' ' . ReaderConnection::shareLock($this->connection) . '',
            [$this->roleRules->keys(), $after?->bytes() ?? str_repeat("\0", 16)],
            [ArrayParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return list<string> */
    public function permissions(string $id): array
    {
        return $this->roleRules->permissions($id);
    }

    public function hasAdministrator(): bool
    {
        return false !== $this->connection->fetchOne(
            ('SELECT a.id FROM ' . Tables::ACCOUNT . ' a JOIN ' . Tables::ROLE_ASSIGNMENT
                . ' r ON r.account_id=a.id JOIN ' . Tables::ROLE . ' role_row ON role_row.id=r.role_id
            WHERE a.kind=\'user\' AND a.state=\'active\' AND a.activated_at IS NOT NULL AND r.scope_key=\'global\' AND CAST(role_row.role_key AS BINARY) IN (?) LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$this->roleRules->granting(CoreAction::RolesManage->value)],
            [ArrayParameterType::STRING],
        );
    }
}

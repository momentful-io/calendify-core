<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Current configured exact-action grants, including a human provider's genuinely owned account scope. @internal */
final readonly class RoleGrants
{
    private const OWN_ACCOUNT = ('EXISTS (SELECT 1 FROM ' . Tables::ACCOUNT . ' principal JOIN '
        . Tables::OWNERSHIP_SCOPE . ' own_scope ON own_scope.publisher_id=principal.id AND own_scope.resolved=1
        JOIN ' . Tables::OWNERSHIP_MEMBER . ' own_member ON own_member.scope_id=own_scope.id AND own_member.account_id=principal.id
        WHERE principal.id=a.account_id AND principal.kind=\'user\')');

    public function __construct(private Connection $connection, private RoleRules $roleRules) {}

    public function allows(
        string $account,
        string $action,
        ?string $publisher = null,
        ?string $publication = null,
    ): bool {
        $keys = $this->roleRules->granting($action);
        $own = $publisher === $account ? $this->ownKeys($action) : [];
        if ([] === $keys && [] === $own) {
            return false;
        }

        return false !== $this->connection->fetchOne(
            ('SELECT a.id FROM ' . Tables::ROLE_ASSIGNMENT . ' a JOIN ' . Tables::ROLE . ' r ON r.id=a.role_id
            WHERE a.account_id=? AND ((CAST(r.role_key AS BINARY) IN (?) AND (a.scope_key=\'global\' OR a.publisher_id=? OR a.publication_id=?))
                OR (CAST(r.role_key AS BINARY) IN (?) AND a.scope_key=\'global\' AND ') . self::OWN_ACCOUNT
            . ')) LIMIT 1 ' . ReaderConnection::shareLock($this->connection) . '',
            [$account, $keys, $publisher, $publication, $own],
            [
                ParameterType::STRING,
                ArrayParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ArrayParameterType::STRING,
            ],
        );
    }

    /** A provider may exercise configured owner actions only in their still genuinely owned human account.
     * @return list<string>
     */
    private function ownKeys(string $action): array
    {
        $rules = $this->roleRules;

        return in_array($action, $rules->permissions('calendify.publisher_owner'), true) ? $rules->granting(
            CoreAction::PublisherCreate->value,
        ) : [];
    }

    /** @param list<string> $publications
     * @return array<string,true>
     */
    public function publications(string $account, string $action, array $publications): array
    {
        $keys = $this->roleRules->granting($action);
        $own = $this->ownKeys($action);
        if ([] === $publications || ([] === $keys && [] === $own)) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT target.id FROM ' . Tables::PUBLICATION . ' target
            JOIN ' . Tables::ROLE_ASSIGNMENT . ' a ON a.account_id=? AND (a.scope_key=\'global\' OR a.publisher_id=target.publisher_id OR a.publication_id=target.id)
            JOIN ' . Tables::ROLE . ' r ON r.id=a.role_id WHERE target.id IN (?) AND (CAST(r.role_key AS BINARY) IN (?)
                OR (CAST(r.role_key AS BINARY) IN (?) AND a.scope_key=\'global\' AND target.publisher_id=a.account_id AND ')
            . self::OWN_ACCOUNT . ')) ' . ReaderConnection::shareLock($this->connection) . '',
            [$account, $publications, $keys, $own],
            [ParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING],
        );

        return array_fill_keys(array_map(static fn(array $row): string => (string) $row['id'], $rows), true);
    }

    /** @return array<string,true> Current exact-action scopes; callers still intersect credential limits. */
    public function scopes(string $account, string $action): array
    {
        $keys = $this->roleRules->granting($action);
        $own = $this->ownKeys($action);
        if ([] === $keys && [] === $own) {
            return [];
        }
        $rows = $this->connection->fetchFirstColumn(
            ('SELECT CASE WHEN CAST(r.role_key AS BINARY) IN (?) THEN a.scope_key ELSE CONCAT(\'publisher:\',a.account_id) END
            FROM ' . Tables::ROLE_ASSIGNMENT . ' a JOIN ' . Tables::ROLE . ' r ON r.id=a.role_id WHERE a.account_id=? AND (CAST(r.role_key AS BINARY) IN (?)
                OR (CAST(r.role_key AS BINARY) IN (?) AND a.scope_key=\'global\' AND ') . self::OWN_ACCOUNT . ')) '
            . ReaderConnection::shareLock($this->connection) . '',
            [$keys, $account, $keys, $own],
            [ArrayParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING],
        );

        return array_fill_keys($rows, true);
    }
}

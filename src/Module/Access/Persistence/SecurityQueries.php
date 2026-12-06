<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class SecurityQueries
{
    public function __construct(private Connection $connection, private RoleRules $roleRules) {}

    /**
     * @return array<string,mixed>|false
     */
    public function currentClientGrant(Identity $credential, string $account, bool $write): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,publisher_id,publication_id,security_version,revoked_at,expires_at>UTC_TIMESTAMP(6) live FROM '
                . Tables::API_CLIENT_CREDENTIAL . ' WHERE public_uuid=? AND account_id=? ') . ($write ? 'FOR UPDATE'
                : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$credential->bytes(), $account],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return list<mixed>
     */
    public function clientActions(array $row): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT action_key FROM ' . Tables::API_CLIENT_SCOPE
                . ' WHERE credential_id=? ORDER BY action_key LIMIT 65 ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$row['id']],
        );
    }

    /**
     * @param array<string,array<string,mixed>> $accounts
     * @param array{publisher:string,publisher_id:?string,publication_id:?string} $resolved
     */
    public function insertCredential(
        ClientSecret $secret,
        array $accounts,
        array $resolved,
        DateTimeImmutable $now,
        DateTimeImmutable $expiresAt,
    ): int|string {
        return $this->connection->insert(
            Tables::API_CLIENT_CREDENTIAL,
            [
                'public_uuid' => $secret->selector->bytes(),
                'account_id' => $accounts['target']['id'],
                'publisher_id' => $resolved['publisher_id'],
                'publication_id' => $resolved['publication_id'],
                'token_hash' => $secret->digest(),
                'security_version' => $accounts['target']['security_version'],
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s.u'),
            ],
            ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY],
        );
    }

    public function insertedCredential(): int|string
    {
        return $this->connection->lastInsertId();
    }

    public function insertClientAction(int|string $internal, string $action): int|string
    {
        return $this->connection->insert(
            Tables::API_CLIENT_SCOPE,
            ['credential_id' => $internal, 'action_key' => $action],
        );
    }

    public function credentialAccount(Identity $credential): mixed
    {
        return $this->connection->fetchOne(
            'SELECT a.public_uuid FROM ' . Tables::API_CLIENT_CREDENTIAL . ' c JOIN ' . Tables::ACCOUNT
            . ' a ON a.id=c.account_id WHERE c.public_uuid=?',
            [$credential->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,array<string,mixed>> $accounts
     *
     * @return array<string,mixed>|false
     */
    public function lockCredential(Identity $credential, array $accounts, mixed $target): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,revoked_at FROM ' . Tables::API_CLIENT_CREDENTIAL
            . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$credential->bytes(), $accounts[(string) Identity::fromBytes((string) $target)]['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function revokeCredential(DateTimeImmutable $now, array $row): int|string
    {
        return $this->connection->update(
            Tables::API_CLIENT_CREDENTIAL,
            ['revoked_at' => $now->format('Y-m-d H:i:s.u')],
            ['id' => $row['id']],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function credentialPublication(Identity $resource): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,publisher_id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=? FOR UPDATE',
            [$resource->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function credentialClock(): mixed
    {
        return $this->connection->fetchOne('SELECT UTC_TIMESTAMP(6)');
    }

    /**
     * @return array<string,mixed>|false
     */
    public function clientLoginCandidate(ClientSecret $secret): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT a.public_uuid account_uuid,c.security_version FROM ' . Tables::API_CLIENT_CREDENTIAL . ' c JOIN '
            . Tables::ACCOUNT . ' a ON a.id=c.account_id WHERE c.public_uuid=?',
            [$secret->selector->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $account
     *
     * @return array<string,mixed>|false
     */
    public function lockClientLogin(ClientSecret $secret, array $account): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT token_hash,expires_at FROM ' . Tables::API_CLIENT_CREDENTIAL
            . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$secret->selector->bytes(), $account['id']],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    public function clientLoginClock(): mixed
    {
        return $this->connection->fetchOne('SELECT UTC_TIMESTAMP(6)');
    }

    /**
     * @return list<mixed>
     */
    public function liveSessionActions(string $account, AuthenticatedAccount $actor, bool $write): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT id FROM ' . Tables::ACCOUNT_ACTION . ' WHERE account_id=? AND family_id=? AND kind=\'refresh\'
            AND security_version=? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6) LIMIT 2 ')
            . ($write ? 'FOR UPDATE' : '' . ReaderConnection::shareLock($this->connection) . ''),
            [$account, $actor->sessionFamily?->bytes(), $actor->securityVersion],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function namedRole(string $key): array|false
    {
        return ConfiguredRoles::project(
            $this->roleRules,
            $this->connection->fetchAssociative(
                ('SELECT public_uuid,role_key FROM ' . Tables::ROLE . ' WHERE role_key=? ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$key],
            ),
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function roleDefinition(Identity $role): array|false
    {
        return ConfiguredRoles::project(
            $this->roleRules,
            $this->connection->fetchAssociative(
                ('SELECT id,role_key FROM ' . Tables::ROLE . ' WHERE public_uuid=? ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
                [$role->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /**
     * @param array<string,mixed> $definition
     */
    public function existingRoleAssignment(string $target, array $definition, string $key): mixed
    {
        return $this->connection->fetchOne(
            'SELECT public_uuid FROM ' . Tables::ROLE_ASSIGNMENT
            . ' WHERE account_id=? AND role_id=? AND scope_key=? FOR UPDATE',
            [$target, $definition['id'], $key],
        );
    }

    /**
     * @param array<string,mixed> $definition
     */
    public function insertRoleAssignment(
        Identity $id,
        string $target,
        array $definition,
        RoleScope $scope,
        ?string $scopeId,
        string $key,
    ): int|string {
        return $this->connection->insert(
            Tables::ROLE_ASSIGNMENT,
            [
                'public_uuid' => $id->bytes(),
                'account_id' => $target,
                'role_id' => $definition['id'],
                'publisher_id' => 'publisher' === $scope->kind ? $scopeId : null,
                'publication_id' => 'publication' === $scope->kind ? $scopeId : null,
                'scope_key' => $key,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function assignmentAccount(Identity $assignment): mixed
    {
        return $this->connection->fetchOne(
            'SELECT acc.public_uuid FROM ' . Tables::ROLE_ASSIGNMENT . ' a JOIN ' . Tables::ACCOUNT
            . ' acc ON acc.id=a.account_id WHERE a.public_uuid=?',
            [$assignment->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockRoleAssignment(Identity $id, string $target): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::ROLE_ASSIGNMENT . ' WHERE public_uuid=? AND account_id=? FOR UPDATE',
            [$id->bytes(), $target],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function lockRoleDefinition(array $row): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ROLE . ' WHERE id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$row['role_id']],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function deleteRoleAssignment(array $row): int|string
    {
        return $this->connection->delete(Tables::ROLE_ASSIGNMENT, ['id' => $row['id']]);
    }

    public function roleScopeId(string $kind, Identity $resource): mixed
    {
        if ('publisher' === $kind) {
            return $this->connection->fetchOne(
                'SELECT id FROM ' . Tables::ACCOUNT . ' WHERE public_uuid=? AND kind=\'managed\' FOR UPDATE',
                [$resource->bytes()],
                [ParameterType::BINARY],
            );
        }

        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=? FOR UPDATE',
            [$resource->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function advanceAccountAuthority(string $target): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET security_version=security_version+1, version=version+1 WHERE id=?',
            [$target],
        );
    }

    public function advancePublisherRoles(?string $scope): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET version=version+1 WHERE id=?',
            [$scope],
        );
    }

    public function advancePublicationRoles(?string $scope): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET version=version+1, access_version=access_version+1 WHERE id=?',
            [$scope],
        );
    }
}

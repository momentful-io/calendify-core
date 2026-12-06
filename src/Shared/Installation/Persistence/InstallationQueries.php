<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Installation\Persistence;

use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class InstallationQueries
{
    public const string STORAGE_CONTRACT = 'calendify-storage/1';

    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private RoleRules $roleRules,
    ) {}

    public function timeVersion(): mixed
    {
        return $this->installationState()['time_data_version'] ?? false;
    }

    /**
     * @return array<string,mixed>|false
     */
    public function installationState(): array|false
    {
        $metadata = $this->operationScope->current();
        if (null !== $metadata?->installation) {
            return $metadata->installation;
        }
        $row = $this->connection->fetchAssociative(
            ('SELECT normalization_policy, storage_contract, maintenance,time_data_version FROM '
                . Tables::CORE_INSTALLATION . ' WHERE id=1 ') . ReaderConnection::shareLock($this->connection) . '',
        );
        if (null !== $metadata) {
            $metadata->installation = $row;
        }

        return $row;
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockInstallation(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT namespace_uuid FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 FOR UPDATE',
        );
    }

    public function insertInstallation(Identity $namespace): int|string
    {
        $this->operationScope->installationChanged();

        return $this->connection->insert(
            Tables::CORE_INSTALLATION,
            [
                'id' => 1,
                'namespace_uuid' => $namespace->bytes(),
                'storage_contract' => self::STORAGE_CONTRACT,
                'normalization_policy' => (new AccountKeys())->policyIdentifier(),
                'time_data_version' => (new TimeDataVersion())->current(),
            ],
            ['namespace_uuid' => ParameterType::BINARY],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockBootstrap(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT bootstrap_complete FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 FOR UPDATE',
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockAdministrator(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,kind,state,activated_at,security_version FROM ' . Tables::ACCOUNT
            . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $account
     */
    public function existingAdministratorGrant(array $account): mixed
    {
        return $this->connection->fetchOne(
            'SELECT a.id FROM ' . Tables::ROLE_ASSIGNMENT . ' a JOIN ' . Tables::ROLE
            . ' r ON r.id=a.role_id WHERE a.account_id=? AND a.scope_key=\'global\' AND r.role_key=\'calendify.administrator\'',
            [$account['id']],
        );
    }

    public function administratorRole(): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ROLE . ' WHERE role_key=\'calendify.administrator\' ')
            . ReaderConnection::shareLock($this->connection) . '',
        );
    }

    /**
     * @param array<string,mixed> $account
     */
    public function insertAdministratorGrant(array $account, mixed $role): int|string
    {
        return $this->connection->insert(
            Tables::ROLE_ASSIGNMENT,
            [
                'public_uuid' => Identity::create()->bytes(),
                'account_id' => $account['id'],
                'role_id' => $role,
                'scope_key' => 'global',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $account
     */
    public function advanceAdministrator(array $account): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::ACCOUNT . ' SET security_version=security_version+1, version=version+1 WHERE id=?',
            [$account['id']],
        );
    }

    public function completeBootstrap(): int|string
    {
        return $this->connection->update(
            Tables::CORE_INSTALLATION,
            ['bootstrap_complete' => true],
            ['id' => 1],
            ['bootstrap_complete' => ParameterType::BOOLEAN],
        );
    }

    /**
     * @param array<string,mixed> $account
     */
    public function administratorVersion(array $account): mixed
    {
        return $this->connection->fetchOne(
            'SELECT security_version FROM ' . Tables::ACCOUNT . ' WHERE id=?',
            [$account['id']],
        );
    }

    public function bootstrapComplete(): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT bootstrap_complete FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 ')
            . ReaderConnection::shareLock($this->connection) . '',
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function readAdministrator(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT id,kind,state,activated_at,security_version FROM ' . Tables::ACCOUNT . ' WHERE public_uuid=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $account
     */
    public function readAdministratorGrant(array $account): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT a.id FROM ' . Tables::ROLE_ASSIGNMENT . ' a JOIN ' . Tables::ROLE
                . ' r ON r.id=a.role_id WHERE a.account_id=? AND a.scope_key=\'global\' AND CAST(r.role_key AS BINARY) IN (?) LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account['id'], $this->roleRules->granting(CoreAction::RolesManage->value)],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    public function ensureRole(string $key): void
    {
        if (false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::ROLE . ' WHERE role_key=? FOR UPDATE',
            [$key],
        )) {
            return;
        }
        $label = match ($key) {
            'calendify.administrator' => 'Administrator',
            'calendify.provider' => 'Provider',
            'calendify.publisher_owner' => 'Publisher owner',
            'calendify.moderator_inspector' => 'Moderation inspector',
            default => $key,
        };

        $this->connection->insert(
            Tables::ROLE,
            ['public_uuid' => Identity::create()->bytes(), 'role_key' => $key, 'label' => $label],
            ['public_uuid' => ParameterType::BINARY],
        );
    }
}

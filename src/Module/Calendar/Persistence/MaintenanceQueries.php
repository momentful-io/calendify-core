<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedSourceEligibility;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class MaintenanceQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @return array<string,mixed>|false
     */
    public function configurationStatus(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT maintenance,last_reconciled_at,last_failure_code FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1',
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function scopeStatus(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(maintenance),0) active,
            COALESCE(SUM(last_failure_code IS NOT NULL),0) failed,MAX(last_reconciled_at) reconciled FROM '
            . Tables::CALENDAR_READ_MAINTENANCE,
        );
    }

    public function coreMaintenance(): mixed
    {
        return $this->connection->fetchOne('SELECT maintenance FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1');
    }

    /** @return list<array<string,mixed>> */
    public function searchPublications(int $limit, ?Identity $after, bool $write): array
    {
        $where = null === $after ? '' : ' WHERE public_uuid>?';

        return $this->connection->fetchAllAssociative(
            ('SELECT id,public_uuid FROM ' . Tables::PUBLICATION) . $where . ' ORDER BY public_uuid LIMIT ' . ($limit
                + 1)
            . ($write ? ' FOR UPDATE' : ' LOCK IN SHARE MODE'),
            null === $after ? [] : [$after->bytes()],
            null === $after ? [] : [ParameterType::BINARY],
        );
    }

    public function activePrincipal(Identity $id): mixed
    {
        return $this->connection->fetchOne(
            'SELECT security_version FROM ' . Tables::ACCOUNT
            . ' WHERE public_uuid=? AND kind=\'user\' AND state=\'active\' AND activated_at IS NOT NULL',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function acquireLease(string $lock): mixed
    {
        return $this->connection->fetchOne('SELECT GET_LOCK(?,0)', [$lock]);
    }

    public function releaseLease(string $lock): mixed
    {
        return $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
    }

    public function auditRoot(Identity $root): mixed
    {
        return $this->connection->fetchOne(
            'SELECT p.id FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::COLLECTION
            . ' c ON c.id=p.id WHERE p.public_uuid=?',
            [$root->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function scopeConfigurationEpoch(): mixed
    {
        return $this->connection->fetchOne(
            'SELECT epoch FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1 LOCK IN SHARE MODE',
        );
    }

    public function lockScopeRoot(Identity $root): mixed
    {
        $rootId = $this->connection->fetchOne(
            'SELECT p.id FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::COLLECTION
            . ' c ON c.id=p.id WHERE p.public_uuid=?',
            [$root->bytes()],
            [ParameterType::BINARY],
        );

        return false === $rootId
            ? false
            : $this->connection->fetchOne(
                'SELECT root_id FROM ' . Tables::CALENDAR_READ_MAINTENANCE . ' WHERE root_id=? FOR UPDATE',
                [$rootId],
            );
    }

    public function beginScope(mixed $root, string $epoch): int|string
    {
        return $this->connection->executeStatement(
            'INSERT INTO ' . Tables::CALENDAR_READ_MAINTENANCE . '(root_id,epoch,maintenance) VALUES(?,?,TRUE)
                ON DUPLICATE KEY UPDATE epoch=VALUES(epoch),maintenance=TRUE,last_failure_code=NULL',
            [$root, $epoch],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return array<string,mixed>|false */
    public function lockConfiguration(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT maintenance FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1 FOR UPDATE',
        );
    }

    public function clearResetMetadata(): int|string
    {
        return $this->connection->executeStatement('DELETE FROM ' . Tables::CACHE_COLLECTION_READ_METADATA);
    }

    /**
     * @param array<string,mixed> $values
     */
    public function resetConfiguration(array $values): int|string
    {
        return $this->connection->update(
            Tables::READ_FRESHNESS,
            $values,
            ['id' => 1],
            ['epoch' => ParameterType::BINARY, 'maintenance' => ParameterType::BOOLEAN],
        );
    }

    public function outcomeConfigurationEpoch(): mixed
    {
        return $this->connection->fetchOne(
            'SELECT epoch FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1 LOCK IN SHARE MODE',
        );
    }

    public function outcomeScopeEpoch(string $root): mixed
    {
        return $this->connection->fetchOne(
            'SELECT epoch FROM ' . Tables::CALENDAR_READ_MAINTENANCE . ' WHERE root_id=? FOR UPDATE',
            [$root],
        );
    }

    /**
     * @param array<string,mixed> $values
     */
    public function scopeOutcome(array $values, string $root): int|string
    {
        return $this->connection->update(
            Tables::CALENDAR_READ_MAINTENANCE,
            $values,
            ['root_id' => $root],
            ['maintenance' => ParameterType::BOOLEAN],
        );
    }

    public function lockedAuditRevision(string $key): mixed
    {
        return $this->connection->fetchOne(
            'SELECT read_revision FROM ' . Tables::COLLECTION . ' WHERE id=? LOCK IN SHARE MODE',
            [substr($key, 1)],
        );
    }

    public function auditRevision(string $root): mixed
    {
        return $this->connection->fetchOne('SELECT read_revision FROM ' . Tables::COLLECTION . ' WHERE id=?', [$root]);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<mixed>
     */
    public function nativeRules(array $ids): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT r.id FROM ' . Tables::TIME_RULE . ' r WHERE r.id IN (?) AND (') . FixedSourceEligibility::content(
                'r.content_id',
            ) . ')',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /** @return list<mixed> */
    public function rootKeys(int $limit, ?Identity $after): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT p.public_uuid FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::COLLECTION . ' c ON c.id=p.id')
            . (null === $after ? '' : ' WHERE p.public_uuid>?') . ' ORDER BY p.public_uuid LIMIT ' . ($limit + 1),
            null === $after ? [] : [$after->bytes()],
            null === $after ? [] : [ParameterType::BINARY],
        );
    }
}

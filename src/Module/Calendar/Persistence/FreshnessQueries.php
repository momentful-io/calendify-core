<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class FreshnessQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @return array<string,mixed>|false
     */
    public function scopedMaintenance(string $parent): array|false
    {
        return $this->scopedStates([$parent])[0] ?? false;
    }

    /** @param non-empty-list<string> $roots Current independently admitted root keys, at most 100
     * @return list<array<string,mixed>>
     */
    public function scopedStates(array $roots): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT root_id,epoch,maintenance FROM ' . Tables::CALENDAR_READ_MAINTENANCE
                . ' WHERE root_id IN (?) ORDER BY root_id ')
            . ReaderConnection::shareLock($this->connection),
            [$roots],
            [ArrayParameterType::STRING],
        );
    }

    public function lockFreshness(): mixed
    {
        return $this->connection->fetchOne('SELECT id FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1 FOR UPDATE');
    }

    public function insertFreshness(): int|string
    {
        return $this->connection->insert(
            Tables::READ_FRESHNESS,
            ['id' => 1, 'epoch' => random_bytes(16), 'seal_key' => random_bytes(32)],
            ['epoch' => ParameterType::BINARY, 'seal_key' => ParameterType::BINARY],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function freshnessState(): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT epoch,seal_key,maintenance FROM ' . Tables::READ_FRESHNESS . ' WHERE id=1 ')
            . ReaderConnection::shareLock($this->connection),
        );
    }
}

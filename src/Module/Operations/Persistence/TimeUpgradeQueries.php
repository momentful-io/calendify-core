<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Persistence;

use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class TimeUpgradeQueries
{
    public function __construct(private Connection $connection, private OperationScope $operationScope) {}

    /**
     * @return array<string,mixed>|false
     */
    public function status(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT maintenance,time_data_version,time_upgrade_target,
            time_upgrade_after,time_upgrade_checked,time_upgrade_changed,time_upgrade_failure FROM '
            . Tables::CORE_INSTALLATION . ' WHERE id=1',
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function begin(string $target, array $row): int|string
    {
        $this->operationScope->installationChanged();

        return $this->connection->update(
            Tables::CORE_INSTALLATION,
            [
                'maintenance' => true,
                'time_upgrade_target' => $target,
                'time_upgrade_from' => $row['time_data_version'],
                'time_upgrade_epoch' => random_bytes(16),
                'time_upgrade_after' => 0,
                'time_upgrade_checked' => 0,
                'time_upgrade_changed' => 0,
                'time_upgrade_failure' => null,
            ],
            ['id' => 1],
            ['maintenance' => ParameterType::BOOLEAN, 'time_upgrade_epoch' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return list<array<string,mixed>>
     */
    public function batchSizes(array $row, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT id,OCTET_LENGTH(parameters) parameter_bytes FROM ' . Tables::TIME_RULE . '
        WHERE id>? ORDER BY id LIMIT ') . ($limit + 1) . ' FOR UPDATE',
            [(string) $row['time_upgrade_after']],
        );
    }

    /**
     * @param array<string,mixed> $values
     */
    public function advance(array $values): int|string
    {
        $this->operationScope->installationChanged();

        return $this->connection->update(
            Tables::CORE_INSTALLATION,
            $values,
            ['id' => 1],
            ['maintenance' => ParameterType::BOOLEAN],
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function lockInstallation(): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 FOR UPDATE',
        );
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array<string,mixed>>
     */
    public function rebaseRows(array $ids): array
    {
        $projection = 'r.' . str_replace(',', ',r.', RuleQueries::AUTHORED_COLUMNS);

        return $this->connection->fetchAllAssociative(
            'SELECT ' . $projection . (',p.public_uuid content_uuid
            FROM ' . Tables::TIME_RULE . ' r JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=r.content_id WHERE r.id IN (?) ORDER BY r.id FOR UPDATE'),
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param array<string,mixed> $columns
     * @param array<string,mixed> $row
     */
    public function rebaseRule(array $columns, array $row): int|string
    {
        return $this->connection->update(
            Tables::TIME_RULE,
            $columns,
            ['id' => $row['id']],
            ['temporal_digest' => ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $row
     */
    public function advanceRule(array $row): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::TIME_RULE . ' SET version=version+1 WHERE id=?',
            [$row['id']],
        );
    }

    /**
     * @param array<string,true> $contents
     */
    public function advanceOwners(DateTimeImmutable $now, array $contents): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET version=version+1,updated_at=? WHERE id IN (?)',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                array_map(strval(...), array_keys($contents)),
            ],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $ids
     */
    public function removeCoverage(array $ids): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'series\' AND unit_id IN (?)',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $ids
     */
    public function removeOccurrences(array $ids): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_OCCURRENCE . ' WHERE series_id IN (?)',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    public function failureEpoch(): mixed
    {
        return $this->connection->fetchOne(
            'SELECT time_upgrade_epoch FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1 FOR UPDATE',
        );
    }

    public function failureCode(string $code): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::CORE_INSTALLATION . ' SET time_upgrade_failure=? WHERE id=1',
            [$code],
        );
    }

    public function acquireLease(string $key): mixed
    {
        return $this->connection->fetchOne('SELECT GET_LOCK(?,0)', [$key]);
    }

    public function releaseLease(string $key): mixed
    {
        return $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
    }
}

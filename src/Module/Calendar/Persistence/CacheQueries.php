<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Module\Publishing\Time\SeriesSnapshot;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class CacheQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $binary Internal fixed column names
     */
    public function insertRows(string $table, array $rows, array $binary): void
    {
        foreach (array_chunk($rows, 500) as $batch) {
            $columns = array_keys($batch[0]);
            $values = [];
            $types = [];
            foreach ($batch as $row) {
                foreach ($columns as $column) {
                    $value = $row[$column];
                    $values[] = $value;
                    $types[] = null === $value
                        ? ParameterType::NULL
                        : (\in_array($column, $binary, true) ? ParameterType::BINARY : ParameterType::STRING);
                }
            }
            $placeholders = '(' . implode(',', array_fill(0, \count($columns), '?')) . ')';
            $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES ' . implode(
                ',',
                array_fill(0, \count($batch), $placeholders),
            );
            $this->connection->executeStatement($sql, $values, $types);
        }
    }

    /**
     * @param list<SeriesSnapshot> $snapshots
     *
     * @return list<array<string,mixed>>
     */
    public function coverage(array $snapshots): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT e.* FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' e
            WHERE e.unit_kind=\'series\' AND e.unit_id IN (?)',
            [array_map(static fn(SeriesSnapshot $snapshot): string => $snapshot->seriesKey, $snapshots)],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param array<string,string> $ids
     */
    public function removeCoverage(array $ids): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'series\' AND unit_id IN (?)',
            [array_values($ids)],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param array<string,string> $ids
     */
    public function removeOccurrences(array $ids): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::CACHE_OCCURRENCE . ' WHERE unit_kind=\'series\' AND unit_id IN (?)',
            [array_values($ids)],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $ids
     */
    public function occurrenceRows(array $ids): Result
    {
        return $this->connection->executeQuery(
            'SELECT o.* FROM ' . Tables::CACHE_OCCURRENCE . ' o JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' e
            ON e.unit_kind=o.unit_kind AND e.unit_id=o.unit_id AND e.generation_token=o.generation_token
            WHERE o.unit_kind=\'series\' AND o.unit_id IN (?) ORDER BY o.unit_id,o.occurrence_key',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }
}

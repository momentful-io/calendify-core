<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Existing occurrence/coverage storage for real immutable programme starts.
 * @internal
 */
final readonly class RunCacheQueries
{
    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function runs(string $root, ?string $onlyRun = null): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT run.*,p.public_uuid collection_uuid FROM ' . Tables::COLLECTION_RUN . ' run
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=run.collection_id WHERE run.collection_id=?') . (null
            === $onlyRun ? '' : ' AND run.id=?') . ' ORDER BY run.id ' . ReaderConnection::shareLock($this->connection)
            . '',
            null === $onlyRun ? [$root] : [$root, $onlyRun],
        );
    }

    /** @param list<string> $runs
     * @param list<string>|null $contents
     */
    public function clear(array $runs, ?array $contents = null): void
    {
        if ([] !== $runs) {
            if (null === $contents) {
                $this->connection->executeStatement(
                    'DELETE FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'run\' AND unit_id IN (?)',
                    [$runs],
                    [ArrayParameterType::STRING],
                );
            }
            $this->connection->executeStatement(
                ('DELETE FROM ' . Tables::CACHE_OCCURRENCE . ' WHERE run_id IN (?)') . (null === $contents ? ''
                    : ' AND content_id IN (?)'),
                null === $contents ? [$runs] : [$runs, $contents],
                null === $contents
                    ? [ArrayParameterType::STRING]
                    : [
                        ArrayParameterType::STRING,
                        ArrayParameterType::STRING,
                    ],
            );
        }
    }

    /** @param list<string> $runs
     * @return array<string,array<string,mixed>>
     */
    public function coverage(array $runs): array
    {
        return array_column(
            $this->connection->fetchAllAssociative(
                'SELECT * FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' WHERE unit_kind=\'run\' AND unit_id IN (?)',
                [$runs],
                [ArrayParameterType::STRING],
            ),
            null,
            'unit_id',
        );
    }

    /** @param list<string> $runs
     * @return array<string,int>
     */
    public function rowCounts(array $runs): array
    {
        if ([] === $runs) {
            return [];
        }

        return array_map(
            intval(...),
            $this->connection->fetchAllKeyValue(
                'SELECT e.unit_id,COUNT(o.occurrence_key)
            FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' e LEFT JOIN ' . Tables::CACHE_OCCURRENCE . ' o ON o.unit_kind=e.unit_kind AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token
            WHERE e.unit_kind=\'run\' AND e.unit_id IN (?) GROUP BY e.unit_id',
                [$runs],
                [ArrayParameterType::STRING],
            ),
        );
    }

    /** A supported source write cannot leave an old run unit usable when no
     * current finite root window is available for transactional repair.
     *
     * @param list<string> $roots
     */
    public function invalidateRootCoverage(array $roots): void
    {
        if ([] !== $roots) {
            $this->connection->executeStatement(
                'DELETE e FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' e
                JOIN ' . Tables::COLLECTION_RUN . ' run ON e.unit_kind=\'run\' AND e.unit_id=run.id
                WHERE run.collection_id IN (?)',
                [$roots],
                [ArrayParameterType::STRING],
            );
        }
    }

    /** Write-side complete-unit row metadata, with no member/definition transfer to PHP.
     * @param list<string> $runs
     */
    public function completeCounts(array $runs): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::CACHE_EVALUATION_COVERAGE . ' e SET expected_row_count=
            (SELECT COUNT(*) FROM ' . Tables::CACHE_OCCURRENCE . ' o WHERE o.unit_kind=\'run\' AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token),
            completed_at=UTC_TIMESTAMP(6) WHERE e.unit_kind=\'run\' AND e.unit_id IN (?)',
            [$runs],
            [ArrayParameterType::STRING],
        );
    }

    /** @param array{string,string}|null $after
     * @param list<string>|null $contents
     *
     * @return list<array<string,mixed>>
     */
    public function rules(string $root, ?array $after, ?array $contents = null): array
    {
        $parameters = [$root];
        $types = [ParameterType::STRING];
        $scope = '';
        if (null !== $contents) {
            $scope = ' AND r.content_id IN (?)';
            $parameters[] = $contents;
            $types[] = ArrayParameterType::STRING;
        }
        if (null !== $after) {
            $scope .= ' AND (item.id>? OR (item.id=? AND r.id>?))';
            array_push($parameters, $after[0], $after[0], $after[1]);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }

        return $this->connection->fetchAllAssociative(
            'SELECT r.*,p.public_uuid content_uuid,item.id membership_id,
            item.public_uuid membership_uuid,COALESCE(item.offset_days,0) placement_days,COALESCE(item.offset_seconds,0) placement_seconds
            FROM ' . (null === $contents
                ? ('collection_item item JOIN ' . Tables::TIME_RULE . ' r ON r.content_id=item.child_id')
                : ('time_rule r FORCE INDEX(ix_rule_content) STRAIGHT_JOIN ' . Tables::COLLECTION_ITEM
                    . ' item FORCE INDEX(ix_membership_child) ON item.child_id=r.content_id')) . (' JOIN '
                . Tables::PUBLICATION . ' p ON p.id=r.content_id
            WHERE item.collection_id=?') . $scope . ' ORDER BY item.id,r.id LIMIT 500 ' . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            $parameters,
            $types,
        );
    }
}

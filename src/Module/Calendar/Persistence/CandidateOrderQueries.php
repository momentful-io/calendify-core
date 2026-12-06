<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Shared finite source ordering. All authority and temporal interpretation remain in Core.
 * @internal
 */
final readonly class CandidateOrderQueries
{
    private const string READ_METADATA = "CASE WHEN m.metadata IS NULL THEN NULL ELSE JSON_OBJECT(
        'candidate',JSON_EXTRACT(m.metadata,'$.candidate'),'direct',JSON_EXTRACT(m.metadata,'$.direct'),
        'temporalBounds',JSON_EXTRACT(m.metadata,'$.temporalBounds')) END metadata";

    public function __construct(private Connection $connection, private int $batchSize = 64) {}

    /** @param list<string> $roots
     * @return list<array<string,mixed>>
     */
    public function metadata(array $roots, bool $current = false): array
    {
        if ($current && [] !== $roots) {
            // Serialize repair on its derived header. A collection-wide exclusive
            // lock would also block validation that explicitly acquires the same source lock.
            $this->connection->fetchFirstColumn(
                'SELECT root_id FROM ' . Tables::CACHE_COLLECTION_READ_METADATA . '
                WHERE root_id IN (?) ORDER BY root_id FOR UPDATE',
                [$roots],
                [ArrayParameterType::STRING],
            );
        }

        return [] === $roots
            ? []
            : $this->connection->fetchAllAssociative(
                'SELECT c.id,c.read_revision,m.source_revision,' . ($current ? 'm.metadata' : self::READ_METADATA) . ('
            FROM ' . Tables::COLLECTION . ' c LEFT JOIN ' . Tables::CACHE_COLLECTION_READ_METADATA
                    . ' m ON m.root_id=c.id WHERE c.id IN (?) ORDER BY c.id') . ($current ? ' '
                    . ReaderConnection::shareLock($this->connection) . '' : ''),
                [$roots],
                [ArrayParameterType::STRING],
            );
    }

    /** @param list<string> $roots
     * @return list<string>
     */
    public function survivingRoots(array $roots): array
    {
        return [] === $roots
            ? []
            : array_map(
                strval(...),
                $this->connection->fetchFirstColumn(
                    'SELECT id FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ORDER BY id',
                    [$roots],
                    [ArrayParameterType::STRING],
                ),
            );
    }

    /** Current source edges, captured before removal; avoid a roots × changed-contents cross product.
     * @param list<string> $publications
     *
     * @return array<string,list<string>> Root key prefixed with c
     */
    public function changedScopes(array $publications): array
    {
        $rows = $this->connection->fetchAllAssociative(
            ('(SELECT id root_id,id content_id FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ')
            . ReaderConnection::shareLock($this->connection) . (')
            UNION (SELECT collection_id root_id,child_id content_id FROM ' . Tables::COLLECTION_ITEM
                . ' WHERE child_id IN (?) ') . ReaderConnection::shareLock($this->connection) . ')',
            [$publications, $publications],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );
        $scopes = [];
        foreach ($rows as $row) {
            $scopes['c' . $row['root_id']][] = (string) $row['content_id'];
        }

        return $scopes;
    }

    /** @param list<string>|null $contents */
    public function clear(string $root, ?array $contents = null): void
    {
        $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::CACHE_COLLECTION_ORDER . ' WHERE root_id=?') . (null === $contents ? ''
                : ' AND content_id IN (?)'),
            null === $contents ? [$root] : [$root, $contents],
            null === $contents ? [] : [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /** Current affected roots already captured by changedScopes, including before source removal.
     * @param list<string> $roots
     */
    public function invalidateRoots(array $roots): void
    {
        if ([] === $roots) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE ' . Tables::CACHE_COLLECTION_READ_METADATA . ' m
            SET metadata=JSON_SET(metadata,\'$.candidate.ready\',FALSE)
            WHERE m.root_id IN (?) AND JSON_CONTAINS_PATH(metadata,\'one\',\'$.candidate\')',
            [$roots],
            [ArrayParameterType::STRING],
        );
    }

    /** @param list<string>|null $contents */
    public function insertNative(string $root, ReadWindow $window, ?array $contents = null): int|string
    {
        [$overlap, $values] = $this->overlap('r', $window);

        return $this->connection->executeStatement(
            ('INSERT IGNORE INTO ' . Tables::CACHE_COLLECTION_ORDER . '
            (root_id,domain,sort_start,sort_date,target_key,content_id,rule_id)
            SELECT item.collection_id,r.shape=\'zoned\',COALESCE(r.start_utc,CAST(r.start_date AS DATETIME(6))),
                COALESCE(r.start_date,DATE(r.start_utc)),r.identity_digest,r.content_id,r.id
            FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::TIME_RULE . ' r ON r.content_id=item.child_id
            WHERE item.collection_id=? AND item.offset_days IS NULL AND item.offset_seconds IS NULL
                AND r.read_supported=1 AND NOT EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE . ' patch WHERE patch.rule_id=r.id)
                AND ') . $overlap . (null === $contents ? '' : ' AND r.content_id IN (?)'),
            [$root, ...$values, ...(null === $contents ? [] : [$contents])],
            [...array_fill(0, 7, ParameterType::STRING), ...(null === $contents ? [] : [ArrayParameterType::STRING])],
        );
    }

    /** @return array{string,list<string>} */
    private function overlap(string $alias, ReadWindow $window): array
    {
        return [
            '((' . $alias . ".shape IN ('date','unknown') AND " . $alias . '.start_date<? AND (' . $alias
            . '.end_date>? OR (' . $alias . '.end_date IS NULL AND ' . $alias . '.start_date>=?)))
            OR (' . $alias . ".shape='zoned' AND " . $alias . '.start_utc<? AND (' . $alias . '.end_utc>? OR (' . $alias
            . '.end_utc IS NULL AND ' . $alias . '.start_utc>=?))))',
            [
                (string) $window->dateUntil,
                (string) $window->dateFrom,
                (string) $window->dateFrom,
                $window->utcUntil->format('Y-m-d H:i:s.u'),
                $window->utcFrom->format('Y-m-d H:i:s.u'),
                $window->utcFrom->format('Y-m-d H:i:s.u'),
            ],
        ];
    }

    /** @param list<string>|null $contents */
    public function insertCached(string $root, ReadWindow $window, ?array $contents = null): int|string
    {
        [$overlap, $values] = $this->overlap('o', $window);

        return $this->connection->executeStatement(
            ('INSERT IGNORE INTO ' . Tables::CACHE_COLLECTION_ORDER . '
            (root_id,domain,sort_start,sort_date,target_key,content_id,rule_id,cached_occurrence_key,run_id)
            SELECT item.collection_id,o.shape=\'zoned\',COALESCE(o.start_utc,CAST(o.start_date AS DATETIME(6))),
                COALESCE(o.start_date,DATE(o.start_utc)),o.occurrence_key,o.content_id,o.series_id,o.occurrence_key,o.run_id
            FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::CACHE_OCCURRENCE . ' o ON o.content_id=item.child_id
            JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' coverage ON coverage.unit_kind=o.unit_kind AND coverage.unit_id=o.unit_id
                AND coverage.generation_token=o.generation_token
            LEFT JOIN ' . Tables::COLLECTION_RUN . ' run ON run.id=o.run_id
            WHERE item.collection_id=? AND item.offset_days IS NULL AND item.offset_seconds IS NULL
                AND (o.run_id IS NULL OR (run.collection_id=item.collection_id AND o.placement_path=LOWER(CONCAT(
                    SUBSTR(HEX(item.public_uuid),1,8),\'-\',SUBSTR(HEX(item.public_uuid),9,4),\'-\',SUBSTR(HEX(item.public_uuid),13,4),\'-\',
                    SUBSTR(HEX(item.public_uuid),17,4),\'-\',SUBSTR(HEX(item.public_uuid),21,12)))))
                AND ') . $overlap . (null === $contents ? '' : ' AND o.content_id IN (?)'),
            [$root, ...$values, ...(null === $contents ? [] : [$contents])],
            [...array_fill(0, 7, ParameterType::STRING), ...(null === $contents ? [] : [ArrayParameterType::STRING])],
        );
    }

    /** Preparation-only completeness admission. Ordinary controlled reads consume the published marker. */
    public function missingSeries(string $root, ReadWindow $window, string $identity): mixed
    {
        return $this->connection->fetchOne(
            $this->missingSeriesSql('r.id') . ' LIMIT 1',
            $this->seriesParameters($root, $window, $identity),
            [...array_fill(0, 5, ParameterType::STRING), ParameterType::BINARY],
        );
    }

    private function missingSeriesSql(string $selection): string
    {
        return 'SELECT ' . $selection . (' FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::TIME_RULE . ' r ON r.content_id=item.child_id
            LEFT JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' e ON e.unit_kind=\'series\' AND e.unit_id=r.id
            WHERE item.collection_id=? AND r.shape<>\'relative\'
                AND (r.read_supported=0 OR EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE . ' patch WHERE patch.rule_id=r.id))
                AND (e.unit_id IS NULL OR e.date_from>? OR e.date_until<? OR e.utc_from>? OR e.utc_until<?
                    OR e.preparation_identity IS NULL OR e.preparation_identity<>? OR e.expected_row_count<>(SELECT COUNT(*) FROM '
                . Tables::CACHE_OCCURRENCE . ' o
                        WHERE o.unit_kind=e.unit_kind AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token))');
    }

    /** @return list<string> */
    private function seriesParameters(string $root, ReadWindow $window, string $identity): array
    {
        return [
            $root,
            (string) $window->dateFrom,
            (string) $window->dateUntil,
            $window->utcFrom->format('Y-m-d H:i:s.u'),
            $window->utcUntil->format('Y-m-d H:i:s.u'),
            $identity,
        ];
    }

    /** @return list<string> Bounded work queue derived from incomplete existing units. */
    public function missingContents(string $root, ReadWindow $window, string $identity): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                $this->missingSeriesSql('DISTINCT r.content_id') . ' ORDER BY r.content_id LIMIT 8',
                $this->seriesParameters($root, $window, $identity),
                [...array_fill(0, 5, ParameterType::STRING), ParameterType::BINARY],
            ),
        );
    }

    public function lockRoot(string $root): mixed
    {
        return $this->connection->fetchOne(
            'SELECT c.read_revision FROM ' . Tables::PUBLICATION . ' p JOIN ' . Tables::COLLECTION
            . ' c ON c.id=p.id WHERE p.id=? FOR UPDATE',
            [$root],
        );
    }

    public function rootUuid(string $root): mixed
    {
        return $this->connection->fetchOne('SELECT public_uuid FROM ' . Tables::PUBLICATION . ' WHERE id=?', [$root]);
    }

    /** @return list<array<string,mixed>> */
    public function metadataPage(string $after): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT c.id,c.read_revision,m.source_revision,' . self::READ_METADATA . ('
            FROM ' . Tables::COLLECTION . ' c LEFT JOIN ' . Tables::CACHE_COLLECTION_READ_METADATA
                . ' m ON m.root_id=c.id WHERE c.id>? ORDER BY c.id LIMIT 500'),
            [$after],
        );
    }

    /** @return array<string,mixed> */
    public function sourceKind(string $root): array
    {
        return $this->connection->fetchAssociative(
            'SELECT COALESCE(MAX(r.shape=\'relative\'),0) relative_rules,
            COALESCE(MAX(r.provider_key=\'calendify.fixed\'),0) fixed_rules,COALESCE(MAX(r.provider_key=\'calendify.recurrence\'),0) recurrence_rules,
            COALESCE(MAX(r.provider_key NOT IN (\'calendify.fixed\',\'calendify.recurrence\',\'calendify.relative\')),0) custom_rules
            FROM ' . Tables::COLLECTION_ITEM . ' item LEFT JOIN ' . Tables::TIME_RULE
            . ' r ON r.content_id=item.child_id WHERE item.collection_id=?',
            [$root],
        )
            ?: throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
    }

    /** @param list<string> $contents
     * @return array<string,mixed>
     */
    public function changedKind(array $contents): array
    {
        return $this->connection->fetchAssociative(
            'SELECT COALESCE(MAX(r.shape=\'relative\'),0) relative_rules,
            COALESCE(MAX(r.provider_key=\'calendify.fixed\'),0) fixed_rules,COALESCE(MAX(r.provider_key=\'calendify.recurrence\'),0) recurrence_rules,
            COALESCE(MAX(r.provider_key NOT IN (\'calendify.fixed\',\'calendify.recurrence\',\'calendify.relative\')),0) custom_rules
            FROM ' . Tables::TIME_RULE . ' r WHERE r.content_id IN (?)',
            [$contents],
            [ArrayParameterType::STRING],
        )
            ?: throw new OperationFailed(
                'evaluation.context_changed',
                failureKind: FailureKind::Incomplete,
                failureCode: 'evaluation.incomplete',
            );
    }

    /** @param list<string> $contents */
    public function unsupportedPlacement(string $root, array $contents): mixed
    {
        return $this->connection->fetchOne(
            'SELECT item.id FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.child_id
            WHERE item.collection_id=? AND item.child_id IN (?) AND (p.kind<>\'content\' OR item.offset_days IS NOT NULL OR item.offset_seconds IS NOT NULL) LIMIT 1',
            [$root, $contents],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /** Bounded owner-mark unit admission, not a scan of followed memberships.
     * @param list<string> $contents
     * @param list<string> $preparedRoots
     */
    public function missingSelection(array $contents, array $preparedRoots, ReadWindow $window): mixed
    {
        if ([] === $contents) {
            return false;
        }

        return $this->connection->fetchOne(
            'SELECT r.id FROM ' . Tables::TIME_RULE . ' r
            LEFT JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' e ON e.unit_kind=\'series\' AND e.unit_id=r.id
            WHERE r.content_id IN (?) AND r.shape<>\'relative\' AND
                (r.read_supported=0 OR EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE . ' patch WHERE patch.rule_id=r.id))
                AND (e.unit_id IS NULL OR e.date_from>? OR e.date_until<? OR e.utc_from>? OR e.utc_until<?
                    OR COALESCE((SELECT MAX(item.collection_id IN (?)) FROM ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child)
                        WHERE item.child_id=r.content_id),0)=0) LIMIT 1',
            [
                $contents,
                (string) $window->dateFrom,
                (string) $window->dateUntil,
                $window->utcFrom->format('Y-m-d H:i:s.u'),
                $window->utcUntil->format('Y-m-d H:i:s.u'),
                $preparedRoots,
            ],
            [
                ArrayParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ArrayParameterType::STRING,
            ],
        );
    }

    /** @param list<string> $contents
     * @param array{string,string,string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function selectedCandidates(array $contents, bool $zoned, ReadWindow $window, ?array $after): array
    {
        if ([] === $contents) {
            return [];
        }
        [$nativeOverlap, $nativeValues] = $this->overlap('r', $window);
        [$cachedOverlap, $cachedValues] = $this->overlap('o', $window);
        $shape = $zoned ? "='zoned'" : " IN ('date','unknown')";
        $sql = ('SELECT * FROM (
            SELECT 0 root_id,COALESCE(r.start_utc,CAST(r.start_date AS DATETIME(6))) sort_start,
                COALESCE(r.start_date,DATE(r.start_utc)) sort_date,r.identity_digest target_key,r.content_id,r.id rule_id,
                NULL run_id,r.public_uuid series_uuid,p.public_uuid content_uuid,p.access_version candidate_access_version,r.read_guard,
                \'unit\' original_key,r.shape,r.start_date,r.end_date,r.start_utc,r.end_utc,NULL placement_path,NULL run_uuid,r.provider_key
            FROM ' . Tables::TIME_RULE . ' r JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id
            WHERE r.content_id IN (?) AND r.shape') . $shape . (' AND r.read_supported=1
                AND NOT EXISTS(SELECT 1 FROM ' . Tables::OCCURRENCE_OVERRIDE . ' patch WHERE patch.rule_id=r.id) AND ')
            . $nativeOverlap . ('
            UNION ALL
            SELECT 0 root_id,COALESCE(o.start_utc,CAST(o.start_date AS DATETIME(6))) sort_start,
                COALESCE(o.start_date,DATE(o.start_utc)) sort_date,o.occurrence_key target_key,o.content_id,o.series_id rule_id,
                NULL run_id,r.public_uuid series_uuid,p.public_uuid content_uuid,p.access_version candidate_access_version,r.read_guard,
                o.original_key,o.shape,o.start_date,o.end_date,o.start_utc,o.end_utc,NULL placement_path,NULL run_uuid,r.provider_key
            FROM ' . Tables::CACHE_OCCURRENCE . ' o JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' e ON e.unit_kind=o.unit_kind AND e.unit_id=o.unit_id AND e.generation_token=o.generation_token
            JOIN ' . Tables::TIME_RULE . ' r ON r.id=o.series_id JOIN ' . Tables::PUBLICATION . ' p ON p.id=o.content_id
            WHERE o.content_id IN (?) AND o.run_id IS NULL AND o.shape') . $shape . ' AND ' . $cachedOverlap . ') selected
            WHERE 1=1';
        $parameters = [$contents, ...$nativeValues, $contents, ...$cachedValues];
        $types = [
            ArrayParameterType::STRING,
            ...array_fill(0, 6, ParameterType::STRING),
            ArrayParameterType::STRING,
            ...array_fill(0, 6, ParameterType::STRING),
        ];
        if (null !== $after) {
            $sql .= ' AND (sort_start>? OR (sort_start=? AND (sort_date>? OR (sort_date=? AND target_key>?))))';
            array_push($parameters, $after[0], $after[0], $after[1], $after[1], $after[2]);
            array_push(
                $types,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
            );
        }

        return $this->connection->fetchAllAssociative(
            $sql . ' ORDER BY sort_start,sort_date,target_key LIMIT ' . $this->batchSize,
            $parameters,
            $types,
        );
    }

    /** @param list<string> $roots
     * @param list<string> $runs
     * @param array{string,string,string,string}|null $after Native sort/civil/target/root keyset
     *
     * @return list<array<string,mixed>>
     */
    public function candidates(
        array $roots,
        array $runs,
        bool $zoned,
        ReadWindow $window,
        ?array $after = null,
        ?string $unitIdentity = null,
        bool $nativeOnly = false,
    ): array {
        if ($nativeOnly) {
            return (new UnitCandidateQueries($this->connection, $this->batchSize))->native(
                $roots,
                $zoned,
                $window,
                $after,
            );
        }
        if (null !== $unitIdentity) {
            return (new UnitCandidateQueries($this->connection, $this->batchSize))->candidates(
                $roots,
                $runs,
                $zoned,
                $window,
                $after,
                $unitIdentity,
            );
        }
        $scope = $bindings = $types = [];
        if ([] !== $roots) {
            $scope[] = '(ordered.root_id IN (?) AND ordered.run_id IS NULL)';
            $bindings[] = $roots;
            $types[] = ArrayParameterType::STRING;
        }
        if ([] !== $runs) {
            $scope[] = 'ordered.run_id IN (?)';
            $bindings[] = $runs;
            $types[] = ArrayParameterType::STRING;
        }
        [$overlap, $values] = $this->orderedOverlap($zoned, $window);
        array_push($bindings, ...$values);
        array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        [$seek, $seekValues, $seekTypes] = $this->orderedSeek($after);
        array_push($bindings, ...$seekValues);
        array_push($types, ...$seekTypes);
        $index = 1 === \count($roots) && [] === $runs ? 'PRIMARY' : 'ix_collection_order_time';

        return [] === $scope
            ? []
            : $this->connection->fetchAllAssociative(
                ('SELECT STRAIGHT_JOIN ordered.*,r.public_uuid series_uuid,
            p.public_uuid content_uuid,p.access_version candidate_access_version,r.read_guard,
            COALESCE(o.original_key,\'unit\') original_key,COALESCE(o.shape,r.shape) shape,
            IF(ordered.cached_occurrence_key IS NULL,r.start_date,o.start_date) start_date,
            IF(ordered.cached_occurrence_key IS NULL,r.end_date,o.end_date) end_date,
            IF(ordered.cached_occurrence_key IS NULL,r.start_utc,o.start_utc) start_utc,
            IF(ordered.cached_occurrence_key IS NULL,r.end_utc,o.end_utc) end_utc,o.placement_path,run.public_uuid run_uuid,r.provider_key
            FROM ' . Tables::CACHE_COLLECTION_ORDER . ' ordered FORCE INDEX (') . $index . ((')
            STRAIGHT_JOIN ' . Tables::TIME_RULE . ' r ON r.id=ordered.rule_id STRAIGHT_JOIN ' . Tables::PUBLICATION . ' p ON p.id=ordered.content_id
            LEFT JOIN ') . Tables::CACHE_OCCURRENCE . ' o ON o.occurrence_key=ordered.cached_occurrence_key
            LEFT JOIN ' . Tables::COLLECTION_RUN . ' run ON run.id=ordered.run_id
            WHERE ordered.domain=') . (int) $zoned . ' AND (' . implode(' OR ', $scope) . ')' . $overlap . $seek . '
            ORDER BY ordered.sort_start,ordered.sort_date,ordered.target_key,ordered.root_id LIMIT ' . $this->batchSize,
                $bindings,
                $types,
            );
    }

    /** @return array{string,list<string>} */
    private function orderedOverlap(bool $zoned, ReadWindow $window): array
    {
        $end = $zoned ? 'end_utc' : 'end_date';
        $until = $zoned ? $window->utcUntil->format('Y-m-d H:i:s.u') : (string) $window->dateUntil . ' 00:00:00.000000';
        $from = $zoned ? $window->utcFrom->format('Y-m-d H:i:s.u') : (string) $window->dateFrom . ' 00:00:00.000000';
        $overlap = ' AND ordered.sort_start<? AND (IF(ordered.cached_occurrence_key IS NULL,r.' . $end . ',o.' . $end . ')>?
            OR (IF(ordered.cached_occurrence_key IS NULL,r.' . $end . ',o.' . $end
            . ') IS NULL AND ordered.sort_start>=?))';

        return [$overlap, [$until, $zoned ? $from : (string) $window->dateFrom, $from]];
    }

    /** @param array{string,string,string,string}|null $after
     * @return array{string,list<string>,list<ParameterType>}
     */
    private function orderedSeek(?array $after): array
    {
        if (null === $after) {
            return ['', [], []];
        }
        $seek = ' AND (ordered.sort_start>? OR (ordered.sort_start=? AND (ordered.sort_date>? OR (ordered.sort_date=? AND
                (ordered.target_key>? OR (ordered.target_key=? AND ordered.root_id>?))))))';

        return [
            $seek,
            [$after[0], $after[0], $after[1], $after[1], $after[2], $after[2], $after[3]],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
                ParameterType::BINARY,
                ParameterType::STRING,
            ],
        ];
    }
}

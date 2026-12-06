<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Advancing time candidates from native rules and existing complete unit generations.
 * The caller admits the root/run set and applies current item authority/rule fences.
 *
 * @internal
 */
final readonly class UnitCandidateQueries
{
    public function __construct(private Connection $connection, private int $batchSize = 64) {}

    /** @param list<string> $roots
     * @param list<string> $runs
     * @param array{string,string,string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function candidates(
        array $roots,
        array $runs,
        bool $zoned,
        ReadWindow $window,
        ?array $after,
        string $identity,
    ): array {
        $rows = [
            ...$this->native($roots, $zoned, $window, $after),
            ...$this->cached($roots, $runs, $zoned, $window, $after, $identity),
        ];
        usort($rows, static fn(array $left, array $right): int
            => strcmp($left['sort_start'], $right['sort_start'])
            ?: strcmp($left['sort_date'], $right['sort_date']) ?: strcmp($left['target_key'], $right['target_key']));
        $unique = [];
        foreach ($rows as $row) {
            $key = bin2hex((string) $row['target_key']);
            if (isset($unique[$key])) {
                foreach (['shape', 'start_date', 'end_date', 'start_utc', 'end_utc'] as $field) {
                    if ($unique[$key][$field] !== $row[$field]) {
                        throw new OperationFailed(
                            'evaluation.context_changed',
                            failureKind: FailureKind::Incomplete,
                            failureCode: 'evaluation.incomplete',
                        );
                    }
                }
            } else {
                $unique[$key] = $row;
            }
        }

        return array_slice(array_values($unique), 0, $this->batchSize);
    }

    /** @param list<string> $roots
     * @param array{string,string,string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function native(array $roots, bool $zoned, ReadWindow $window, ?array $after): array
    {
        if ([] === $roots) {
            return [];
        }
        $shape = $zoned ? "r.shape='zoned'" : "r.shape IN ('date','unknown')";
        $start = $zoned ? 'r.start_utc' : 'r.start_date';
        $sortStart = $zoned ? 'r.start_utc' : 'CAST(r.start_date AS DATETIME(6))';
        $sortDate = $zoned ? 'DATE(r.start_utc)' : 'r.start_date';
        [$bounds, $values, $types] = $this->bounds('r', $zoned, $window, $after, 'r.identity_digest');
        $index = $zoned ? 'ix_source_utc' : 'ix_source_date';
        $source = Tables::TIME_RULE . ' r FORCE INDEX(' . $index . ')';
        $scope = ('COALESCE((SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child)
                WHERE item.child_id=r.content_id AND item.collection_id IN (?)
                    AND item.offset_days IS NULL AND item.offset_seconds IS NULL LIMIT 1),0)=1');
        if ($this->preferMembers($roots, $zoned, $after)) {
            $source = ('(SELECT DISTINCT child_id FROM ' . Tables::COLLECTION_ITEM . (' FORCE INDEX(ix_membership_scope_child)
                WHERE collection_id IN (?) AND offset_days IS NULL AND offset_seconds IS NULL) members
                STRAIGHT_JOIN ' . Tables::TIME_RULE
                    . ' r FORCE INDEX(ix_rule_read_content) ON r.content_id=members.child_id'));
            $scope = '1';
        }

        return $this->connection->fetchAllAssociative(
            "SELECT 0 root_id,$sortStart sort_start,$sortDate sort_date,r.identity_digest target_key,
            r.content_id,r.id rule_id,NULL run_id,r.public_uuid series_uuid,p.public_uuid content_uuid,
            p.access_version candidate_access_version,r.read_guard,'unit' original_key,r.shape,r.start_date,r.end_date,
            r.start_utc,r.end_utc,NULL placement_path,NULL run_uuid,r.provider_key
            FROM $source STRAIGHT_JOIN " . Tables::PUBLICATION . " p ON p.id=r.content_id
            WHERE $scope
                AND $shape AND r.read_supported=1 AND NOT EXISTS(SELECT 1 FROM " . Tables::OCCURRENCE_OVERRIDE . " patch WHERE patch.rule_id=r.id)
                AND $bounds ORDER BY $start,r.identity_digest LIMIT " . $this->batchSize,
            [$roots, ...$values],
            [ArrayParameterType::STRING, ...$types],
        );
    }

    /** @param array{string,string,string,string}|null $after
     * @return array{string,list<string>,list<ParameterType>}
     */
    private function bounds(string $alias, bool $zoned, ReadWindow $window, ?array $after, string $target): array
    {
        $column = $zoned ? 'start_utc' : 'start_date';
        $end = $zoned ? 'end_utc' : 'end_date';
        $from = $zoned ? $window->utcFrom->format('Y-m-d H:i:s.u') : (string) $window->dateFrom;
        $until = $zoned ? $window->utcUntil->format('Y-m-d H:i:s.u') : (string) $window->dateUntil;
        $sql = "$alias.$column<? AND ($alias.$end>? OR ($alias.$end IS NULL AND $alias.$column>=?))";
        $values = [$until, $from, $from];
        $types = array_fill(0, 3, ParameterType::STRING);
        if (null !== $after) {
            $start = $zoned ? $after[0] : $after[1];
            $sql .= " AND ($alias.$column>? OR ($alias.$column=? AND $target>?))";
            array_push($values, $start, $start, $after[2]);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY);
        }

        return [$sql, $values, $types];
    }

    /** @param list<string> $roots
     * @param array{string,string,string,string}|null $after
     */
    private function preferMembers(array $roots, bool $zoned, ?array $after): bool
    {
        if ((!$zoned && null !== $after) || \count($roots) > 8) {
            return false;
        }
        $estimated = (int) $this->connection->fetchOne(
            'SELECT TABLE_ROWS FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'' . Tables::TIME_RULE . '\'',
        );
        if ($estimated < 200_000) {
            return false;
        }
        $limit = intdiv($estimated, 8) + 1;
        $members = (int) $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM (SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX(ix_membership_scope_child)
            WHERE collection_id IN (?) LIMIT ') . $limit . ') work',
            [$roots],
            [ArrayParameterType::STRING],
        );

        return $members < $limit;
    }

    /** @param list<string> $roots
     * @param list<string> $runs
     * @param array{string,string,string,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    private function cached(
        array $roots,
        array $runs,
        bool $zoned,
        ReadWindow $window,
        ?array $after,
        string $identity,
    ): array {
        if ([] === $roots && [] === $runs) {
            return [];
        }
        $shape = $zoned ? "o.shape='zoned'" : "o.shape IN ('date','unknown')";
        $start = $zoned ? 'o.start_utc' : 'o.start_date';
        $sortStart = $zoned ? 'o.start_utc' : 'CAST(o.start_date AS DATETIME(6))';
        $sortDate = $zoned ? 'DATE(o.start_utc)' : 'o.start_date';
        [$bounds, $values, $types] = $this->bounds('o', $zoned, $window, $after, 'o.occurrence_key');
        [$scope, $parameters, $parameterTypes] = $this->cachedScope($roots, $runs);
        $index = $zoned ? 'ix_occurrence_order_utc' : 'ix_occurrence_order_date';

        return $this->connection->fetchAllAssociative(
            "SELECT 0 root_id,$sortStart sort_start,$sortDate sort_date,o.occurrence_key target_key,
            o.content_id,o.series_id rule_id,o.run_id,r.public_uuid series_uuid,p.public_uuid content_uuid,
            p.access_version candidate_access_version,r.read_guard,o.original_key,o.shape,o.start_date,o.end_date,
            o.start_utc,o.end_utc,o.placement_path,run.public_uuid run_uuid,r.provider_key
            FROM " . Tables::CACHE_OCCURRENCE . " o FORCE INDEX($index)
            STRAIGHT_JOIN " . Tables::CACHE_EVALUATION_COVERAGE . ' e ON e.unit_kind=o.unit_kind AND e.unit_id=o.unit_id AND e.generation_token=o.generation_token
            STRAIGHT_JOIN ' . Tables::TIME_RULE . ' r ON r.id=o.series_id STRAIGHT_JOIN ' . Tables::PUBLICATION . ' p ON p.id=o.content_id
            LEFT JOIN ' . Tables::COLLECTION_RUN . " run ON run.id=o.run_id
            WHERE ($scope) AND e.preparation_identity=? AND $shape AND $bounds ORDER BY $start,o.occurrence_key LIMIT "
            . $this->batchSize,
            [...$parameters, $identity, ...$values],
            [...$parameterTypes, ParameterType::BINARY, ...$types],
        );
    }

    /** @param list<string> $roots
     * @param list<string> $runs
     *
     * @return array{string,list<list<string>>,list<ArrayParameterType>}
     */
    private function cachedScope(array $roots, array $runs): array
    {
        $scopes = $parameters = $types = [];
        if ([] !== $roots) {
            $scopes[] = ('(o.run_id IS NULL AND COALESCE((SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child)
                WHERE item.child_id=o.content_id AND item.collection_id IN (?)
                    AND item.offset_days IS NULL AND item.offset_seconds IS NULL LIMIT 1),0)=1)');
            $parameters[] = $roots;
            $types[] = ArrayParameterType::STRING;
        }
        if ([] !== $runs) {
            $scopes[] = 'o.run_id IN (?)';
            $parameters[] = $runs;
            $types[] = ArrayParameterType::STRING;
        }

        return [implode(' OR ', $scopes), $parameters, $types];
    }
}

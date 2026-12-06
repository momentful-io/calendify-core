<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Relational availability proof only; no definitions, membership graph or policy verdicts.
 * @internal
 */
final readonly class UnitPreparationQueries
{
    public function __construct(private Connection $connection) {}

    public function hasFacts(): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT unit_id FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' LIMIT 1',
        );
    }

    /** Bounded work hint, never completeness/authority or an output limit.
     * @return array{members:int,estimated_rules:int}
     */
    public function rootWork(string $root): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT
            (SELECT COUNT(*) FROM (SELECT id FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX(ix_membership_order)
                WHERE collection_id=? LIMIT 2001) frontier) members,
            (SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\''
            . Tables::TIME_RULE . '\') estimated_rules',
            [$root],
        );

        return [
            'members' => (int) ($row['members'] ?? 2001),
            'estimated_rules' => (int) ($row['estimated_rules'] ?? 0),
        ];
    }

    /** @param list<string> $roots
     * @return list<string>
     */
    public function complexRoots(array $roots): array
    {
        $nested = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT item.collection_id FROM ' . Tables::PUBLICATION . (' p FORCE INDEX(ix_publication_type)
            STRAIGHT_JOIN ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child) ON item.child_id=p.id
            WHERE p.kind=\'collection\' AND item.collection_id IN (?)'),
            [$roots],
            [ArrayParameterType::STRING],
        );
        // Split ranges keep the common NULL/NULL prefix out of the work. A broad
        // two-column OR scanned every membership in the measured alternative.
        $offsets = $this->connection->fetchFirstColumn(
            '(SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX(ix_membership_offsets)
            WHERE offset_days IS NOT NULL AND collection_id IN (?)) UNION
            (SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM . ' FORCE INDEX(ix_membership_offsets)
            WHERE offset_days IS NULL AND offset_seconds IS NOT NULL AND collection_id IN (?))',
            [$roots, $roots],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );

        return array_values(array_unique(array_map(strval(...), [...$nested, ...$offsets])));
    }

    /** Check exceptional units before looking up their source memberships. Complete
     * empty generations are valid; a missing/incompatible unit needs canonical work.
     *
     * @param list<string> $roots
     *
     * @return list<string>
     */
    public function missingSeries(array $roots, ReadWindow $window, string $identity): array
    {
        // Keep the large general-rule proof uncorrelated. The smaller override
        // frontier uses direct generation PK lookups instead of a dependent
        // subquery; both require the same complete current generation.
        $missing = ('(r.provider_key NOT IN (\'calendify.fixed\',\'calendify.recurrence\') OR r.id NOT IN (
            SELECT e.unit_id FROM ' . Tables::CACHE_EVALUATION_COVERAGE . ' e
            WHERE e.unit_kind=\'series\' AND e.preparation_identity=?
                AND e.date_from<=? AND e.date_until>=? AND e.utc_from<=? AND e.utc_until>=?
                AND e.expected_row_count=(SELECT COUNT(*) FROM ' . Tables::CACHE_OCCURRENCE
            . ' o WHERE o.unit_kind=e.unit_kind AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token)))');
        $parts = [
            ('time_rule r FORCE INDEX(ix_rule_general)
                STRAIGHT_JOIN ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child) ON item.child_id=r.content_id
                WHERE r.read_supported=0 AND r.shape<>\'relative\' AND ') . $missing . ' AND item.collection_id IN (?)',
            ('occurrence_override patch STRAIGHT_JOIN ' . Tables::TIME_RULE . ' r FORCE INDEX(ix_rule_unit_lookup) ON r.id=patch.rule_id
                LEFT JOIN ') . Tables::CACHE_EVALUATION_COVERAGE . (' e ON e.unit_kind=\'series\' AND e.unit_id=r.id
                    AND e.preparation_identity=? AND e.date_from<=? AND e.date_until>=? AND e.utc_from<=? AND e.utc_until>=?
                STRAIGHT_JOIN ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child) ON item.child_id=r.content_id
                WHERE r.read_supported=1 AND r.shape<>\'relative\'
                    AND (r.provider_key NOT IN (\'calendify.fixed\',\'calendify.recurrence\') OR e.unit_id IS NULL OR e.expected_row_count<>
                        (SELECT COUNT(*) FROM ') . Tables::CACHE_OCCURRENCE
            . ' o WHERE o.unit_kind=e.unit_kind AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token)) AND item.collection_id IN (?)',
        ];
        $bad = [];
        foreach ($parts as $part) {
            array_push(
                $bad,
                ...$this->connection->fetchFirstColumn(
                    'SELECT DISTINCT item.collection_id FROM ' . $part,
                    [$identity, ...$this->bounds($window), $roots],
                    [ParameterType::BINARY, ...array_fill(0, 4, ParameterType::STRING), ArrayParameterType::STRING],
                ),
            );
        }

        return array_values(array_unique(array_map(strval(...), $bad)));
    }

    /** @return list<string> */
    private function bounds(ReadWindow $window): array
    {
        return [
            (string) $window->dateFrom,
            (string) $window->dateUntil,
            $window->utcFrom->format('Y-m-d H:i:s.u'),
            $window->utcUntil->format('Y-m-d H:i:s.u'),
        ];
    }

    /** @param list<string> $roots
     * @return list<string>
     */
    public function missingRuns(array $roots, ReadWindow $window, string $identity): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT run.collection_id
            FROM ' . Tables::COLLECTION_RUN . ' run LEFT JOIN ' . Tables::CACHE_EVALUATION_COVERAGE . ' e ON e.unit_kind=\'run\' AND e.unit_id=run.id
            WHERE run.collection_id IN (?) AND (e.unit_id IS NULL OR e.preparation_identity IS NULL OR e.preparation_identity<>?
                OR e.date_from>? OR e.date_until<? OR e.utc_from>? OR e.utc_until<? OR e.expected_row_count<>
                    (SELECT COUNT(*) FROM ' . Tables::CACHE_OCCURRENCE
                . ' o WHERE o.unit_kind=e.unit_kind AND o.unit_id=e.unit_id AND o.generation_token=e.generation_token))',
                [$roots, $identity, ...$this->bounds($window)],
                [ArrayParameterType::STRING, ParameterType::BINARY, ...array_fill(0, 4, ParameterType::STRING)],
            ),
        );
    }
}

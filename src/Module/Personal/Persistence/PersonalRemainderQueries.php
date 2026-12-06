<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Conservative source proof after an authorized native page prefix; never a result count or authority verdict.
 * @internal
 */
final readonly class PersonalRemainderQueries
{
    public function __construct(private Connection $connection) {}

    /** Simple zero-offset roots only. Unknown providers, exceptions and unproved bounds retain canonical work.
     * @param list<string> $roots
     * @param list<string> $nativeRoots Run sources whose absolute units have not been selected publicly
     * @param list<string> $relativeProviders Installed identity-independent shared-unit contracts
     *
     * @return array<string,true> Roots with no required remainder before the shared page lookahead
     */
    public function emptyRoots(
        array $roots,
        array $nativeRoots,
        ReadWindow $window,
        string $dateUntil,
        string $relativeUntil,
        ?string $minimumAnchor,
        bool $recurrence,
        array $relativeProviders,
    ): array {
        if (!$this->currentSource($roots)) {
            return [];
        }
        $date = $recurrence ? "(r.provider_key='calendify.recurrence' AND r.calendar_key='gregorian' AND r.variant_key='default'
            AND r.shape IN ('date','unknown') AND ((r.end_date IS NULL AND ?>=?)
                OR (r.end_date IS NOT NULL AND DATEDIFF(r.end_date,r.start_date)<=DATEDIFF(?,?))))" : '0';
        $parameters = $recurrence ? [(string) $window->dateFrom, $dateUntil, (string) $window->dateFrom, $dateUntil]
            : [];
        $types = array_fill(0, \count($parameters), ParameterType::STRING);
        $relative = '0';
        if ([] !== $relativeProviders && null !== $minimumAnchor) {
            $relative = "(r.provider_key IN (?) AND r.calendar_key='gregorian' AND r.variant_key='default'
                AND r.shape='relative' AND r.relative_context_free=1 AND r.parameter_bytes<=65536
                AND r.offset_days>=0 AND (r.relative_result_shape IN ('date','unknown')
                    OR (r.relative_result_shape='zoned' AND r.gap_policy='skip'
                        AND (r.duration_mode='elapsed' OR (r.duration_mode='wall' AND r.fold_policy='earlier' AND r.end_fold_policy='later'))))
                AND DATE_ADD(?,INTERVAL r.offset_days DAY)>=?)";
            array_push($parameters, $relativeProviders, $minimumAnchor, $relativeUntil);
            array_push($types, ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }
        $parameters[] = $roots;
        $types[] = ArrayParameterType::STRING;
        $possible = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT item.collection_id FROM (
            SELECT r.content_id FROM ' . Tables::TIME_RULE . " r FORCE INDEX(ix_rule_remainder)
            WHERE r.read_supported=0 AND NOT COALESCE(($date OR $relative),0)
            UNION
            SELECT r.content_id FROM " . Tables::OCCURRENCE_OVERRIDE . ' patch STRAIGHT_JOIN ' . Tables::TIME_RULE . " r FORCE INDEX(ix_rule_unit_lookup) ON r.id=patch.rule_id
            WHERE NOT (r.read_supported=1 AND patch.original_key='unit' AND patch.action='exclude')
            ) remaining STRAIGHT_JOIN " . Tables::COLLECTION_ITEM . ' item FORCE INDEX(ix_membership_child) ON item.child_id=remaining.content_id
            WHERE item.collection_id IN (?)',
            $parameters,
            $types,
        );
        $native = [] === $nativeRoots
            ? []
            : $this->connection->fetchFirstColumn(
                'SELECT DISTINCT item.collection_id FROM ' . Tables::COLLECTION_ITEM . (' item FORCE INDEX(ix_membership_scope_child)
            STRAIGHT_JOIN ' . Tables::TIME_RULE . ' r FORCE INDEX(ix_rule_read_content) ON r.content_id=item.child_id
            WHERE item.collection_id IN (?) AND r.read_supported=1'),
                [$nativeRoots],
                [ArrayParameterType::STRING],
            );

        return array_fill_keys(
            array_values(array_diff($roots, array_map(strval(...), $possible), array_map(strval(...), $native))),
            true,
        );
    }

    /** Source-changing writes advance these revisions. Compare the snapshot before trusting its pure proof;
     * locking only admitted roots avoids a locking scan over unrelated installation rules.
     *
     * @param list<string> $roots
     */
    private function currentSource(array $roots): bool
    {
        $sql = ('SELECT id,read_revision FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ORDER BY id');
        $snapshot = $this->connection->fetchAllKeyValue($sql, [$roots], [ArrayParameterType::STRING]);
        $current = $this->connection->fetchAllKeyValue(
            $sql . ' ' . ReaderConnection::shareLock($this->connection) . '',
            [$roots],
            [ArrayParameterType::STRING],
        );

        return $snapshot === $current && \count($current) === \count($roots);
    }

    /** @param list<string> $roots
     * @return array<string,string>
     */
    public function currentRevisions(array $roots): array
    {
        return $this->connection->fetchAllKeyValue(
            ('SELECT id,read_revision FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ORDER BY id ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$roots],
            [ArrayParameterType::STRING],
        );
    }
}

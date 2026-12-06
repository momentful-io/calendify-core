<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class FixedReadQueries
{
    private const array FIELDS = ['publisher_id', 'kind', 'visibility', 'state', 'moderation_state'];

    public function __construct(private Connection $connection) {}

    /** @param list<string> $grouping
     * @return list<array<string,mixed>>
     */
    public function representatives(string $parent, array $grouping, bool $current = false): array
    {
        $recurrence = "(r.provider_key='calendify.recurrence' AND r.calendar_key='gregorian' AND r.variant_key='default'
            AND r.shape IN ('date','unknown') AND o.id IS NULL)";
        $native = '(r.read_supported=1 AND o.id IS NULL)';
        $relative = "(r.provider_key='calendify.relative' AND r.calendar_key='gregorian' AND r.variant_key='default'
            AND r.shape='relative' AND r.rrule IS NULL AND r.timezone IS NULL AND r.parameter_bytes<=65536
            AND r.offset_days>=0 AND o.id IS NULL AND (r.relative_result_shape IN ('date','unknown')
                OR (r.relative_result_shape='zoned' AND r.gap_policy='skip'
                    AND (r.duration_mode='elapsed' OR (r.duration_mode='wall' AND r.fold_policy='earlier' AND r.end_fold_policy='later')))))";
        $cancelled = "(r.read_supported=1 AND o.original_key='unit' AND o.action='exclude')";
        // Source grouping avoids fully hydrating members; its row count selects an existing query strategy.
        $representatives = 'SELECT MIN(p.id) id,SUM(COUNT(*)) OVER () total_members,
            MAX(p.kind<>\'content\' OR item.offset_days IS NOT NULL OR item.offset_seconds IS NOT NULL) exceptional,
            COALESCE(MIN(r.read_supported),1) supported,MAX(o.id IS NOT NULL) overrides,MAX(r.id IS NOT NULL) rules,
            MAX(IF(' . $native . ',1,0)) bounds_native,
            MAX(IF(' . $relative . ',1,0)) bounds_relative,
            MAX(IF(r.id IS NULL OR ' . $native . ' OR ' . $recurrence . ' OR ' . $relative . ' OR ' . $cancelled . ',0,1)) bounds_other,
            MAX(IF(' . $recurrence . (',COALESCE(DATEDIFF(r.end_date,r.start_date),0),NULL)) bounds_recurrence_days
            FROM ' . Tables::COLLECTION_ITEM . (' item STRAIGHT_JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.child_id
            LEFT JOIN ') . Tables::TIME_RULE . ' r ON r.content_id=p.id LEFT JOIN ' . Tables::OCCURRENCE_OVERRIDE . ' o ON o.rule_id=r.id
            WHERE item.collection_id=? GROUP BY ') . implode(',', $grouping) . ($current ? ' '
                . ReaderConnection::shareLock($this->connection) . '' : '');
        $sql = 'SELECT p.id,p.public_uuid,p.publisher_id,p.kind,p.visibility,p.state,p.moderation_state,p.default_locale,
            p.version,p.access_version,p.type_key type_key,c.canonical_schedule_id,l.context_content_id,
            c.event_status,c.spoken_locale,representatives.total_members,
            representatives.exceptional,representatives.supported,representatives.overrides,representatives.rules,
            representatives.bounds_native,representatives.bounds_relative,representatives.bounds_other,representatives.bounds_recurrence_days
            FROM (' . $representatives . ((') representatives STRAIGHT_JOIN ' . Tables::PUBLICATION . ' p ON p.id=representatives.id
            LEFT JOIN ') . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION
                . ' l ON l.id=p.id ORDER BY p.id LIMIT 501') . ($current ? ' ' . ReaderConnection::shareLock(
                    $this->connection,
                ) . '' : '');
        $groups = $this->connection->fetchAllAssociative($sql, [$parent]);

        return $groups;
    }

    /**
     * @param list<array<string,mixed>> $visible
     *
     * @return list<mixed>
     */
    public function followedCandidates(array $visible, string $roots): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT child_id FROM ' . Tables::COLLECTION_ITEM . ' item FORCE INDEX (ix_membership_child)
            WHERE child_id IN (?) AND offset_days IS NULL AND offset_seconds IS NULL
            AND EXISTS(SELECT 1 FROM JSON_TABLE(?, \'$[*]\' COLUMNS(root_id BIGINT UNSIGNED PATH \'$\')) follow_scope WHERE follow_scope.root_id=item.collection_id)
            AND ') . FixedSourceEligibility::content('item.child_id'),
            [array_column($visible, 'content_id'), $roots],
            [ArrayParameterType::STRING, ParameterType::STRING],
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     *
     * @return list<array<string,mixed>>
     */
    public function currentRules(array $rows): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT id,content_id,public_uuid,read_guard FROM ' . Tables::TIME_RULE
                . ' FORCE INDEX (PRIMARY) WHERE id IN (?) ORDER BY id ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [array_column($rows, 'id')],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $batch
     *
     * @return list<mixed>
     */
    public function exceptionalDirectChildren(string $root, array $batch): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT DISTINCT child_id FROM ' . Tables::COLLECTION_ITEM . '
                WHERE collection_id=? AND child_id IN (?) ORDER BY child_id',
            [$root, $batch],
            [ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    public function hasFixedRules(string $where, string $parent): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT r.id FROM ' . Tables::TIME_RULE . ' r JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id
                JOIN ' . Tables::CONTENT . ' c ON c.id=p.id WHERE (') . $where . ') AND ('
            . FixedSourceEligibility::content('r.content_id') . ') LIMIT 1',
            [$parent],
        );
    }

    /**
     * @param list<mixed> $parameters
     * @param list<ParameterType|ArrayParameterType> $types
     *
     * @return list<array<string,mixed>>
     */
    public function firstRows(string $sql, array $parameters, array $types): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, $types);
    }

    /**
     * @param list<mixed> $parameters
     * @param list<ParameterType|ArrayParameterType> $types
     *
     * @return list<array<string,mixed>>
     */
    public function nextRows(string $sql, array $parameters, array $types): array
    {
        return $this->connection->fetchAllAssociative($sql, $parameters, $types);
    }

    /** Current successor after a representative leaves its group; caller holds the root source fence.
     * @param array<string,mixed> $previous
     */
    public function groupSuccessor(string $root, array $previous): ?string
    {
        $id = $this->connection->fetchOne(
            ('SELECT item.child_id FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.child_id
            WHERE item.collection_id=? AND ') . $this->groupPredicate($previous) . ' ORDER BY item.child_id LIMIT 1 '
            . ReaderConnection::shareLock($this->connection) . '',
            [$root],
        );

        return false === $id ? null : (string) $id;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function groupPredicate(array $row): string
    {
        $parts = [];
        foreach (self::FIELDS as $field) {
            $parts[] = 'CAST(p.' . $field . " AS BINARY)=X'" . bin2hex((string) $row[$field]) . "'";
        }

        return '(' . implode(' AND ', $parts) . ')';
    }

    /** @return list<string> */
    public function grouping(): array
    {
        return array_map(
            static fn(string $field): string => 'publisher_id' === $field ? 'p.publisher_id'
                : 'CAST(p.' . $field
                . ' AS BINARY)',
            self::FIELDS,
        );
    }

    /** @param array<string,mixed> $row */
    public function groupTerm(array $row, ?string $publication): string
    {
        return $this->groupPredicate($row) . (null === $publication ? '' : ' AND p.id=' . $this->keys([$publication]));
    }

    /** @param list<string> $ids */
    public function keys(array $ids): string
    {
        foreach ($ids as $id) {
            if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
                throw new LogicException('reader.invalid_internal_key');
            }
        }

        return implode(',', $ids);
    }

    public function publicationTerm(string $id): string
    {
        return '(p.id=' . $this->keys([$id]) . ')';
    }

    /** @param list<string> $terms */
    public function anyTerms(array $terms): string
    {
        return [] === $terms ? '0' : implode(' OR ', $terms);
    }

    public function rootPredicate(string $predicate): string
    {
        return ('EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_ITEM
                . ' item WHERE item.collection_id=? AND item.child_id=r.content_id) AND (') . $predicate . ')';
    }

    /** An approximate planning hint with no effect on eligible rows or their order. */
    public function preferMemberLeadingUtc(int $workRows, bool $completeWindow): bool
    {
        if (!$completeWindow && $workRows < 1024) {
            return false;
        }
        $estimatedRules = (int) $this->connection->fetchOne(
            'SELECT TABLE_ROWS FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'' . Tables::TIME_RULE . '\'',
        );

        return $estimatedRules >= max(200_000, $workRows * 8);
    }

    public function sourcePredicate(string $predicate, bool $supported): string
    {
        return $predicate . ($supported ? '' : ' AND (' . FixedSourceEligibility::content('r.content_id') . ')');
    }
}

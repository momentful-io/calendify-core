<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Shared\Persistence\Connection\CompactReadRow;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** Bounded current membership keysets, joined only after the indexed limit.
 * @internal
 */
final readonly class CalendarMemberships
{
    public function __construct(private Connection $connection, private bool $compact = false) {}

    /**
     * @param array{int, string}|null $after
     * @param bool $snapshot Privileged maintenance enumeration without shared locks; ordinary mode locks only in an active transaction
     *
     * @return list<array<string, mixed>>
     */
    public function batch(
        string $parent,
        ?array $after,
        bool $metadata = true,
        ?string $admission = null,
        bool $snapshot = false,
    ): array {
        $cursor = null === $after ? '' : ' AND (item.position>? OR (item.position=? AND item.id>?))';
        $parameters = [$parent];
        if (null !== $after) {
            $parameters = [...$parameters, $after[0], $after[0], $after[1]];
        }
        $projection = $this->projection($metadata, $admission);
        $innerLock = $snapshot ? '' : ReaderConnection::nestedShareLock($this->connection);
        $outerLock = $snapshot ? '' : ' ' . ReaderConnection::shareLock($this->connection) . '';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . $projection . ('
            FROM (SELECT item.id,item.public_uuid,item.child_id,item.position,item.offset_days,item.offset_seconds
                FROM ' . Tables::COLLECTION_ITEM . ' item WHERE item.collection_id=?') . $cursor . '
                ORDER BY item.position,item.id LIMIT 500 ' . $innerLock . (') item
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.child_id
            LEFT JOIN ' . Tables::CONTENT . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION . ' l ON l.id=p.id
            ORDER BY item.position,item.id') . $outerLock,
            $parameters,
        );

        return $rows;
    }

    private function projection(bool $metadata, ?string $admission): string
    {
        $projection = $this->compact ? CompactReadRow::PUBLICATION : 'p.*';
        $projection = $metadata ? $projection . ',
            c.canonical_schedule_id,c.event_status,c.spoken_locale,l.context_content_id,
            item.id membership_id,item.public_uuid membership_uuid,item.position membership_position,item.offset_days,item.offset_seconds'
            : 'p.id,c.id content_lock,l.id collection_lock,item.id membership_id,item.position membership_position,item.offset_days,item.offset_seconds';
        if (null !== $admission) {
            $projection .= ',CASE WHEN (' . $admission . ') THEN 1 ELSE 0 END admitted';
        }

        return $projection;
    }
}

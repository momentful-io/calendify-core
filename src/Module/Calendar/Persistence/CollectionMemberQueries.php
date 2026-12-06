<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Persistence\Fixed\FixedSourceEligibility;
use Calendify\Core\Shared\Persistence\Connection\CompactReadRow;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** @internal Bounded member SQL; application discovery owns visibility and traversal. */
final readonly class CollectionMemberQueries
{
    /** @param list<string> $deferred */
    public function __construct(
        private Connection $connection,
        private array $deferred = [],
        private ?RelativeMembershipQuery $relative = null,
        private ?ReadWindow $fixedWindow = null,
        private string $fixedDateMode = 'overlap',
    ) {}

    /**
     * @param list<string> $roots
     * @param array{string,int,string}|null $after
     *
     * @return list<array<string,mixed>>
     */
    public function fetch(array $roots, ?array $after): array
    {
        $cursor = null === $after ? ''
            : ' AND (item.collection_id>? OR (item.collection_id=? AND (item.position>? OR (item.position=? AND item.id>?))))';
        [$join, $parameters, $types] = $this->relative?->join() ?? ['', [], []];
        $parameters[] = $roots;
        $types[] = ArrayParameterType::STRING;
        [$relative, $relativeParameters, $relativeTypes] = $this->relative?->predicate() ?? ['', [], []];
        $parameters = [...$parameters, ...$relativeParameters];
        $types = [...$types, ...$relativeTypes];
        $deferred = '';
        if ([] !== $this->deferred) {
            $deferred = ' AND NOT (item.collection_id IN (?) AND item.offset_days IS NULL AND item.offset_seconds IS NULL AND '
                . FixedSourceEligibility::content('item.child_id') . ')';
            $parameters[] = $this->deferred;
            $types[] = ArrayParameterType::STRING;
        }
        $fixed = '';
        if (null !== $this->fixedWindow) {
            [$fixed, $fixedParameters] = FixedSourceEligibility::possibleInWindow(
                $this->fixedWindow,
                $this->fixedDateMode,
            );
            array_push($parameters, ...$fixedParameters);
            array_push($types, ...array_fill(0, \count($fixedParameters), ParameterType::STRING));
        }
        if (null !== $after) {
            array_push($parameters, $after[0], $after[0], $after[1], $after[1], $after[2]);
        }
        $sql = 'SELECT ' . CompactReadRow::PUBLICATION . (',
            c.canonical_schedule_id,c.event_status,c.spoken_locale,l.context_content_id,
            item.collection_id membership_parent,item.id membership_id,item.public_uuid membership_uuid,
            item.position membership_position,item.offset_days,item.offset_seconds
            FROM (SELECT item.id,item.public_uuid,item.collection_id,item.child_id,item.position,item.offset_days,item.offset_seconds
                FROM ' . Tables::COLLECTION_ITEM . ' item') . $join . ' WHERE item.collection_id IN (?)' . $relative
            . $deferred . $fixed . $cursor . '
                ORDER BY item.collection_id,item.position,item.id LIMIT 500 ' . ReaderConnection::nestedShareLock(
                $this->connection,
            ) . (') item
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.child_id LEFT JOIN ' . Tables::CONTENT
                . ' c ON c.id=p.id LEFT JOIN ' . Tables::COLLECTION . ' l ON l.id=p.id
            ORDER BY item.collection_id,item.position,item.id ') . ReaderConnection::shareLock($this->connection) . '';
        $rows = $this->connection->fetchAllAssociative($sql, $parameters, $types);

        return $rows;
    }
}

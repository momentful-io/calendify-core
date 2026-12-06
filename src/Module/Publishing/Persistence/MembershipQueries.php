<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class MembershipQueries
{
    public function __construct(private Connection $connection) {}

    /** Direct placement metadata only; never authored text, payloads or generated occurrences.
     * @return list<array<string,mixed>>
     */
    public function members(string $parent, ?Identity $after, int $limit): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT m.public_uuid,m.position,m.offset_days,m.offset_seconds,child.public_uuid child_uuid,
            (child.main_collection_id=m.collection_id AND NOT EXISTS(SELECT 1 FROM ' . Tables::COLLECTION_ITEM . ' other
                WHERE other.collection_id=m.collection_id AND other.child_id=m.child_id AND other.id<>m.id)) clears_main
            FROM ' . Tables::COLLECTION_ITEM . ' m JOIN ' . Tables::PUBLICATION . ' child ON child.id=m.child_id
            WHERE m.collection_id=?') . (null === $after ? '' : ' AND m.public_uuid>?')
            . ' ORDER BY m.public_uuid LIMIT ' . $limit . ' ' . ReaderConnection::shareLock($this->connection) . '',
            null === $after ? [$parent] : [$parent, $after->bytes()],
            null === $after ? [ParameterType::STRING] : [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @return list<array<string, mixed>> */
    public function graphNeighbors(string $node, bool $up): array
    {
        $sql = $up
            ? ('SELECT collection_id id,\'collection\' kind FROM ' . Tables::COLLECTION_ITEM . ' WHERE child_id=?')
            : ('SELECT item.child_id id,p.kind FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=item.child_id WHERE item.collection_id=?');

        return $this->connection->fetchAllAssociative(
            $sql . ' ' . ReaderConnection::shareLock($this->connection) . '',
            [$node],
        );
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    public function requiredMainMembership(array $parent, array $child): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id=? AND child_id=? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$parent['id'], $child['id']],
        );
    }

    /**
     * @param array<string,mixed> $child
     */
    public function currentMainCollection(array $child): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT main_collection_id FROM ' . Tables::PUBLICATION . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$child['id']],
        );
    }

    /**
     * @param array<string,mixed> $child
     */
    public function setMainCollection(?string $target, array $child): int|string
    {
        return $this->connection->update(Tables::PUBLICATION, ['main_collection_id' => $target], ['id' => $child['id']],
        );
    }

    /**
     * @param array<string,mixed> $child
     */
    public function mainCollectionBeforeDetach(array $child): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT main_collection_id FROM ' . Tables::PUBLICATION . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$child['id']],
        );
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    public function otherMainMembership(array $parent, array $child, Identity $placement): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::COLLECTION_ITEM
                . ' WHERE collection_id=? AND child_id=? AND public_uuid<>? LIMIT 1 ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
            [$parent['id'], $child['id'], $placement->bytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $child
     */
    public function clearMainCollection(array $child): int|string
    {
        return $this->connection->update(Tables::PUBLICATION, ['main_collection_id' => null], ['id' => $child['id']]);
    }

    /**
     * @param array<string,mixed> $child
     */
    public function advanceMainCollectionVersion(DateTimeImmutable $now, array $child): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET version=version+1,updated_at=? WHERE id=?',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $child['id'],
            ],
        );
    }

    /**
     * @param array<string,mixed> $child
     */
    public function mainCollectionVersion(array $child): mixed
    {
        return $this->connection->fetchOne('SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?', [$child['id']],
        );
    }

    /**
     * @param array<string,mixed> $child
     *
     * @return list<mixed>
     */
    public function childTimeShapes(array $child): array
    {
        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT shape FROM ' . Tables::TIME_RULE . ' WHERE content_id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$child['id']],
        );
    }

    /** Current existing direct contexts, metadata only; no related display/private payload.
     * @return list<string>
     */
    public function recurrenceParentTypes(string $child): array
    {
        $rows = $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT p.type_key FROM ' . Tables::COLLECTION_ITEM . ' m JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=m.collection_id WHERE m.child_id=? ORDER BY p.type_key LIMIT 1001 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$child],
        );
        if (\count($rows) > 1000) {
            throw new OperationFailed('time.recurrence_context_limit');
        }

        return array_map(strval(...), $rows);
    }

    /** @return list<array<string,mixed>> Nonlocking advisory parent metadata with the ordinary effective-audience observation. */
    public function recurrenceParents(string $child): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT p.*,' . PublicationQueries::mainAudience(true) . (' main_audience_ok FROM '
                . Tables::COLLECTION_ITEM . ' m JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=m.collection_id WHERE m.child_id=? ORDER BY p.type_key,p.public_uuid LIMIT 1001'),
            [$child],
        );
        if (\count($rows) > 1000) {
            throw new OperationFailed('time.recurrence_context_limit');
        }

        return $rows;
    }

    /** @param array<string,mixed> $child
     * @return list<string> supported recurrence definitions only; shape alone cannot imply frequency
     */
    public function childRecurrenceRules(array $child): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                ('SELECT DISTINCT rrule FROM ' . Tables::TIME_RULE
                    . ' WHERE content_id=? AND provider_key=\'calendify.recurrence\' ORDER BY rrule LIMIT 1001 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$child['id']],
            ),
        );
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    public function existingChild(array $parent, array $child): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id=? AND child_id=? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$parent['id'], $child['id']],
        );
    }

    /**
     * @param array<string,mixed> $parent
     */
    public function memberCount(array $parent): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$parent['id']],
        );
    }

    public function topologyChildKind(Identity $child): mixed
    {
        return $this->connection->fetchOne(
            'SELECT kind FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=?',
            [$child->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function topologyPlacementChild(Identity $collection, Identity $placement): mixed
    {
        return $this->connection->fetchOne(
            'SELECT child.public_uuid FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION
            . ' parent ON parent.id=item.collection_id JOIN ' . Tables::PUBLICATION
            . ' child ON child.id=item.child_id WHERE parent.public_uuid=? AND item.public_uuid=?',
            [$collection->bytes(), $placement->bytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    public function insertMembership(Identity $id, MembershipDraft $draft, array $parent, array $child): int|string
    {
        return $this->connection->insert(
            Tables::COLLECTION_ITEM,
            [
                'public_uuid' => $id->bytes(),
                'collection_id' => $parent['id'],
                'child_id' => $child['id'],
                'position' => $draft->position,
                'offset_days' => $draft->offsetDays,
                'offset_seconds' => $draft->offsetSeconds,
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
    }

    public function removeMembership(string $parent, Identity $placement): int|string
    {
        return $this->connection->executeStatement(
            'DELETE FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id=? AND public_uuid=?',
            [$parent, $placement->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    public function reviseMembership(MembershipDraft $draft, string $parent, Identity $placement): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::COLLECTION_ITEM
            . ' SET position=?,offset_days=?,offset_seconds=? WHERE collection_id=? AND public_uuid=?',
            [$draft->position, $draft->offsetDays, $draft->offsetSeconds, $parent, $placement->bytes()],
            [
                ParameterType::INTEGER,
                null === $draft->offsetDays ? ParameterType::NULL : ParameterType::INTEGER,
                null === $draft->offsetSeconds ? ParameterType::NULL : ParameterType::INTEGER,
                ParameterType::STRING,
                ParameterType::BINARY,
            ],
        );
    }

    /**
     * @param array<string,mixed> $parent
     */
    public function advanceMembershipVersion(DateTimeImmutable $now, array $parent): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::PUBLICATION . ' SET version=version+1,updated_at=? WHERE id=?',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $parent['id'],
            ],
        );
    }

    /**
     * @param array<string,mixed> $parent
     */
    public function membershipVersion(array $parent): mixed
    {
        return $this->connection->fetchOne('SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?', [$parent['id']],
        );
    }

    public function placementChild(Identity $collection, Identity $placement, bool $current = false): ?Identity
    {
        $uuid = $this->connection->fetchOne(
            ('SELECT child.public_uuid FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION
                . ' parent ON parent.id=item.collection_id JOIN ' . Tables::PUBLICATION
                . ' child ON child.id=item.child_id WHERE parent.public_uuid=? AND item.public_uuid=?') . ($current
                ? ' ' . ReaderConnection::shareLock($this->connection) . '' : ''),
            [$collection->bytes(), $placement->bytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return false === $uuid ? null : Identity::fromBytes((string) $uuid);
    }

    /** @return array<string, mixed>|false */
    public function placementFields(string $parent, Identity $placement): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT position,offset_days,offset_seconds FROM ' . Tables::COLLECTION_ITEM
                . ' WHERE collection_id=? AND public_uuid=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$parent, $placement->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    public function placementChildKey(string $parent, Identity $placement): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT child_id FROM ' . Tables::COLLECTION_ITEM . ' WHERE collection_id=? AND public_uuid=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$parent, $placement->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    /** @param array<string, mixed> $row */
    public function childPayload(array $row): string
    {
        $table = Tables::authoredDetail($row['kind']);
        $field = 'content' === $row['kind'] ? 'attributes' : 'settings';

        return (string) $this->connection->fetchOne(
            'SELECT ' . $field . ' FROM ' . $table . ' WHERE id=? ' . ReaderConnection::shareLock($this->connection)
            . '',
            [$row['id']],
        );
    }
}

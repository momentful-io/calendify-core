<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Dto\ScheduleRoom;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Core-owned room associations; caller owns current authority and the collection lock. @internal */
final readonly class ScheduleRoomQueries
{
    public function __construct(
        private Connection $connection,
        private LocationQueries $locationQueries,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    /** Canonical parent identities only; caller admits each parent before reading any stream.
     * @param list<string> $contents Already admitted selected content keys
     *
     * @return list<string> Binary parent UUIDs
     */
    public function parentsForContents(array $contents): array
    {
        if ([] === $contents) {
            return [];
        }

        return $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT p.public_uuid FROM ' . Tables::CONTENT . ' c
            JOIN ' . Tables::PUBLICATION . ' p ON p.id=c.canonical_schedule_id
            WHERE c.id IN (?) AND c.location_id IS NOT NULL ORDER BY p.public_uuid ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$contents],
            [ArrayParameterType::STRING],
        );
    }

    /** @param list<array<string,mixed>> $contents Already admitted selected content rows
     * @param list<array<string,mixed>> $parents Independently admitted canonical parents
     *
     * @return array<string,string> Internal content key => current nonnull stream URL
     */
    public function streamsForContents(array $contents, array $parents): array
    {
        if ([] === $contents || [] === $parents) {
            return [];
        }
        [$children, $parameters] = PublicationReadRows::admitted($contents, 'child');
        [$admitted, $parentParameters] = PublicationReadRows::admitted($parents, 'cp');

        $rows = $this->connection->fetchAllAssociative(
            ('SELECT c.id,r.live_stream_url,l.publisher_id location_publisher,cp.publisher_id collection_publisher FROM '
                . Tables::CONTENT . ' c
            JOIN ' . Tables::COLLECTION_LOCATION . ' r ON r.collection_id=c.canonical_schedule_id AND r.location_id=c.location_id
            JOIN ' . Tables::PUBLICATION . ' child ON child.id=c.id JOIN ' . Tables::PUBLICATION
                . ' cp ON cp.id=r.collection_id JOIN ' . Tables::LOCATION . ' l ON l.id=r.location_id
            WHERE ') . $children . ' AND ' . $admitted . ' AND r.live_stream_url IS NOT NULL
            ORDER BY c.id ' . ReaderConnection::shareLock($this->connection) . '',
            [...$parameters, ...$parentParameters],
        );
        $streams = [];
        foreach ($rows as $row) {
            if ((string) $row['location_publisher'] !== (string) $row['collection_publisher']) {
                throw new OperationFailed('schedule.invalid_rooms');
            }
            $streams[(string) $row['id']] = (string) $row['live_stream_url'];
        }

        return $streams;
    }

    /** @return list<ScheduleRoom> */
    public function forCollection(string $collection, string $accessVersion): array
    {
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT l.*,r.live_stream_url,p.public_uuid publisher_uuid,cp.publisher_id collection_publisher
            FROM ' . Tables::COLLECTION_LOCATION . ' r JOIN ' . Tables::LOCATION . ' l ON l.id=r.location_id JOIN '
                . Tables::ACCOUNT . ' p ON p.id=l.publisher_id JOIN ' . Tables::PUBLICATION . ' cp ON cp.id=r.collection_id
            WHERE r.collection_id=? AND cp.access_version=? ORDER BY l.public_uuid LIMIT 101 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$collection, $accessVersion],
        );
        if (\count($rows) > 100) {
            throw new OperationFailed('schedule.invalid_rooms');
        }
        $locations = $this->locationQueries;
        $rooms = [];
        foreach ($rows as $row) {
            if ((string) $row['publisher_id'] !== (string) $row['collection_publisher']) {
                throw new OperationFailed('schedule.invalid_rooms');
            }
            $rooms[] = new ScheduleRoom($locations->view($row), $row['live_stream_url']);
        }

        return $rooms;
    }

    public function set(string $collection, string $location, ?string $url, bool $remove): void
    {
        $key = ['collection_id' => $collection, 'location_id' => $location];
        if ($remove) {
            if ($this->masterReferenceQueries->hasIncoming(Tables::COLLECTION_LOCATION)) {
                throw new OperationFailed('schedule.room_references_require_resolution');
            }
            $this->connection->delete(Tables::COLLECTION_LOCATION, $key);

            return;
        }
        $exists = false !== $this->connection->fetchOne(
            'SELECT location_id FROM ' . Tables::COLLECTION_LOCATION
            . ' WHERE collection_id=? AND location_id=? FOR UPDATE',
            [$collection, $location],
        );
        if ($exists) {
            $this->connection->update(Tables::COLLECTION_LOCATION, ['live_stream_url' => $url], $key);

            return;
        }
        if ((int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . Tables::COLLECTION_LOCATION . ' WHERE collection_id=?',
            [$collection],
        ) >= 100) {
            throw new OperationFailed('schedule.rooms_exhausted');
        }
        $this->connection->insert(Tables::COLLECTION_LOCATION, $key + ['live_stream_url' => $url]);
    }
}

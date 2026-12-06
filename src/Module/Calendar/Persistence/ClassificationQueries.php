<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class ClassificationQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @param list<string> $ids
     */
    public function invalidateClassification(array $ids): int|string
    {
        return $this->connection->executeStatement(
            'UPDATE ' . Tables::COLLECTION . ' SET read_revision=read_revision+1 WHERE id IN (?)',
            [$ids],
            [ArrayParameterType::STRING],
        );
    }

    /** Resolve affected current roots before membership/deletion changes can remove their source edges.
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function affectedRoots(array $ids): array
    {
        $rows = $this->connection->fetchFirstColumn(
            ('(SELECT id FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ') . ReaderConnection::shareLock(
                $this->connection,
            ) . (')
            UNION (SELECT collection_id FROM ' . Tables::COLLECTION_ITEM . ' WHERE child_id IN (?) ')
            . ReaderConnection::shareLock($this->connection) . ')',
            [$ids, $ids],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );

        return array_map(strval(...), $rows);
    }

    /** Lock only surviving affected collections in stable order for current-source cache publication.
     * @param list<string> $roots
     *
     * @return list<string>
     */
    public function survivingRoots(array $roots): array
    {
        return array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$roots],
                [ArrayParameterType::STRING],
            ),
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    public function classification(string $root, bool $current = false): array|false
    {
        return $this->connection->fetchAssociative(
            ('SELECT m.source_revision,m.metadata,m.seal,c.read_revision FROM ' . Tables::COLLECTION . ' c
            LEFT JOIN ' . Tables::CACHE_COLLECTION_READ_METADATA . ' m ON m.root_id=c.id WHERE c.id=?') . ($current
                ? ' ' . ReaderConnection::shareLock($this->connection) . '' : ''),
            [$root],
        );
    }

    public function sourceRevision(string $root): mixed
    {
        return $this->connection->fetchOne('SELECT read_revision FROM ' . Tables::COLLECTION . ' WHERE id=?', [$root]);
    }

    public function lockSourceRevision(string $root): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT read_revision FROM ' . Tables::COLLECTION . ' WHERE id=? ') . ReaderConnection::shareLock(
                $this->connection,
            ) . '',
            [$root],
        );
    }

    public function publishClassification(string $encoded, string $seal, string $root, mixed $revision): int|string
    {
        return $this->connection->executeStatement(
            'INSERT INTO ' . Tables::CACHE_COLLECTION_READ_METADATA . '(root_id,source_revision,metadata,seal)
                SELECT id,read_revision,?,? FROM ' . Tables::COLLECTION . ' WHERE id=? AND read_revision=?
                ON DUPLICATE KEY UPDATE source_revision=VALUES(source_revision),metadata=VALUES(metadata),seal=VALUES(seal)',
            [$encoded, $seal, $root, $revision],
            [ParameterType::STRING, ParameterType::BINARY],
        );
    }

    public function publishCandidate(string $root, string $encoded, string $seal): void
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::CACHE_COLLECTION_READ_METADATA . ' SET metadata=?,seal=? WHERE root_id=?',
            [$encoded, $seal, $root],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
    }
}

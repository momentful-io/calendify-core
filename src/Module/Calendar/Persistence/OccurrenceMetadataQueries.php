<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence;

use Calendify\Core\Module\Publishing\Persistence\PublicationReadRows;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** @internal Concrete SQL; application caller owns policy and transaction. */
final readonly class OccurrenceMetadataQueries
{
    public function __construct(private Connection $connection) {}

    /** @param list<array{id:string,access_version:string}> $batch
     * @return list<array<string,mixed>>
     */
    public function metadataRows(array $batch): array
    {
        [$admitted, $parameters] = PublicationReadRows::admitted($batch);
        $sql = ('SELECT p.id,p.public_uuid,p.publisher_id,p.kind,p.type_key type_key,
                p.version,p.default_locale,p.visibility,p.access_version,c.event_status,c.spoken_locale FROM '
                . Tables::PUBLICATION . ' p
                LEFT JOIN ' . Tables::CONTENT . ' c ON c.id=p.id
                WHERE ') . $admitted . ' ORDER BY p.id ' . ReaderConnection::shareLock($this->connection) . '';
        $rows = $this->connection->fetchAllAssociative($sql, $parameters);

        return $rows;
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** @internal Caller holds the erased account and affected originals through one SQL transaction. */
final readonly class ErasureRightsQueries
{
    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function confirmations(Identity $account): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id,public_uuid,publisher_id,uploaded_by,state,rights,version FROM ' . Tables::MEDIA_ASSET . '
            WHERE JSON_UNQUOTE(JSON_EXTRACT(rights,\'$.data.confirmedBy\'))=? ORDER BY public_uuid FOR UPDATE',
            [(string) $account],
        );

        return $rows;
    }

    public function replace(string $asset, string $rights): string
    {
        $this->connection->executeStatement(
            'UPDATE ' . Tables::MEDIA_ASSET . ' SET rights=?,version=version+1 WHERE id=?',
            [$rights, $asset],
        );

        return (string) $this->connection->fetchOne(
            'SELECT version FROM ' . Tables::MEDIA_ASSET . ' WHERE id=?',
            [$asset],
        );
    }
}

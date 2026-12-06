<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Persistence;

use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** Existing retained audit and authoritative aggregate reads only.
 * @internal
 */
final readonly class DiagnosticsQueries
{
    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function accounts(string $since, string $now): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT kind,state,COUNT(*) AS total,SUM(created_at>=? AND created_at<=?) AS created_last_30_days FROM '
            . Tables::ACCOUNT . ' GROUP BY kind,state ORDER BY kind,state',
            [$since, $now],
        );
    }

    /** @return list<array<string,mixed>> */
    public function publications(string $since, string $now): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT kind,type_key,state,visibility,COUNT(*) AS total,SUM(created_at>=? AND created_at<=?) AS created_last_30_days FROM '
            . Tables::PUBLICATION . ' GROUP BY kind,type_key,state,visibility ORDER BY kind,type_key,state,visibility',
            [$since, $now],
        );
    }

    /** @return list<array<string,mixed>> */
    public function dailyCreated(string $since, string $now): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT DATE(created_at) AS day,\'accounts\' AS metric,COUNT(*) AS total FROM ' . Tables::ACCOUNT . ' WHERE kind=\'user\' AND created_at>=? AND created_at<=? GROUP BY DATE(created_at)
            UNION ALL SELECT DATE(created_at) AS day,\'publications\' AS metric,COUNT(*) AS total FROM '
            . Tables::PUBLICATION
            . ' WHERE created_at>=? AND created_at<=? GROUP BY DATE(created_at) ORDER BY day,metric',
            [$since, $now, $since, $now],
        );
    }
}

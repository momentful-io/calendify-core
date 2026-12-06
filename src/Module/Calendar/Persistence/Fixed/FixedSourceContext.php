<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Persistence\Fixed;

use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Strict semantic pagination dependency, independent of optional disposable preparation.
 * @internal
 */
final readonly class FixedSourceContext
{
    public function __construct(private Connection $connection) {}

    /** @param list<mixed> $parameters
     * @param list<ParameterType|ArrayParameterType> $types
     */
    public function digest(string $where, array $parameters, array $types): string
    {
        $hash = hash_init('sha256');
        $after = '0';
        do {
            $rows = $this->connection->fetchAllAssociative(
                ('SELECT r.id,r.public_uuid,p.public_uuid content_uuid,r.read_guard FROM ' . Tables::TIME_RULE . ' r
                JOIN ' . Tables::PUBLICATION . ' p ON p.id=r.content_id JOIN ' . Tables::CONTENT . ' c ON c.id=p.id
                WHERE (') . $where . ') AND r.id>? ORDER BY r.id LIMIT 500',
                [...$parameters, $after],
                $types,
            );
            foreach ($rows as $row) {
                hash_update(
                    $hash,
                    (string) $row['public_uuid'] . (string) $row['content_uuid'] . (string) $row['read_guard'],
                );
                $after = (string) $row['id'];
            }
        } while (500 === \count($rows));

        return hash_final($hash, true);
    }
}

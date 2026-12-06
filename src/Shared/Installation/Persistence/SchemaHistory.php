<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Installation\Persistence;

use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class SchemaHistory
{
    public function __construct(private Connection $connection, private OperationScope $operationScope) {}

    /** @return list<string> */
    public function versions(): array
    {
        $metadata = $this->operationScope->current();
        if (null !== $metadata?->migrationVersions) {
            return $metadata->migrationVersions;
        }
        $versions = array_map(static fn(mixed $value): string => (string) $value,
            $this->connection->fetchFirstColumn(
                'SELECT version FROM ' . Tables::CALENDIFY_MIGRATION_VERSIONS . ' ORDER BY version',
            ));
        if (null !== $metadata) {
            $metadata->migrationVersions = $versions;
        }

        return $versions;
    }
}

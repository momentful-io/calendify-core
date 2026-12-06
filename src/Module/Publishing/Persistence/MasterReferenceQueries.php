<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Shared\Operation\OperationScope;
use Doctrine\DBAL\Connection;

/** Exact installed reference lifecycle; unknown or cross-schema dependents stay guarded.
 * @internal
 */
final readonly class MasterReferenceQueries
{
    public function __construct(private Connection $connection, private OperationScope $operationScope) {}

    /** @param list<array{string,string,string}> $additional Exact additional table/column/constraint triples. */
    public function unmanaged(
        string $target,
        string $table,
        string $column,
        string $constraint,
        array $additional = [],
    ): bool {
        $except = '';
        $parameters = [$target, $table, $constraint, $column];
        foreach ($additional as [$extraTable, $extraColumn, $extraConstraint]) {
            $except .= " AND NOT(k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.CONSTRAINT_NAME=? AND k.COLUMN_NAME=?
                AND k.REFERENCED_COLUMN_NAME='id' AND r.DELETE_RULE='RESTRICT' AND r.UPDATE_RULE IN ('RESTRICT','NO ACTION'))";
            $parameters = [...$parameters, $extraTable, $extraConstraint, $extraColumn];
        }

        return false !== $this->connection->fetchOne(
            "SELECT k.CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME=?
            AND NOT(k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.CONSTRAINT_NAME=? AND k.COLUMN_NAME=?
                AND k.REFERENCED_COLUMN_NAME='id' AND r.DELETE_RULE='RESTRICT' AND r.UPDATE_RULE IN ('RESTRICT','NO ACTION'))"
            . $except . ' LIMIT 1',
            $parameters,
        );
    }

    /** Internal junction rows have no supported incoming extension FK lifecycle. */
    public function hasIncoming(string $table): bool
    {
        $metadata = $this->operationScope->current();
        $key = 'incoming:' . $table;
        if (isset($metadata?->referenceSchemas[$key])) {
            return $metadata->referenceSchemas[$key];
        }
        $hasIncoming = false !== $this->connection->fetchOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=? LIMIT 1',
            [$table],
        );
        if (null !== $metadata) {
            $metadata->referenceSchemas[$key] = $hasIncoming;
        }

        return $hasIncoming;
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Intrinsic selected-space import storage. Core owns custody, consent and the transaction.
 * Never hydrate source identifiers, mapping tuples/hashes or checkpoint payloads.
 *
 * @internal
 */
final readonly class ErasureImportQueries
{
    public function __construct(private Connection $connection, private OperationScope $operationScope) {}

    /** A selected publication's active bindings may only belong to a selected space.
     * @param list<string> $publications
     * @param list<string> $publishers
     */
    public function publicationsSupported(array $publications, array $publishers): bool
    {
        if ([] === $publications) {
            return true;
        }
        $sql = ('SELECT e.id FROM ' . Tables::EXTERNAL_IDENTITY . ' e LEFT JOIN ' . Tables::IMPORT_SOURCE
            . ' s ON s.id=e.import_source_id JOIN ' . Tables::PUBLICATION
            . ' p ON p.id=e.publication_id WHERE e.publication_id IN (?) AND ');
        $parameters = [$publications];
        $types = [ArrayParameterType::STRING];
        if ([] === $publishers) {
            $sql .= '1=1';
        } else {
            $sql .= '(s.id IS NULL OR s.publisher_id NOT IN (?) OR s.publisher_id<>p.publisher_id OR e.target_uuid<>p.public_uuid)';
            $parameters[] = $publishers;
            $types[] = ArrayParameterType::STRING;
        }

        return false === $this->connection->fetchOne($sql . ' LIMIT 1 FOR UPDATE', $parameters, $types);
    }

    /** @param list<string> $publications */
    public function remove(string $publisher, array $publications): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        if (!$this->publisherSupported($publisher, $publications)) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        $sources = $this->connection->fetchFirstColumn(
            'SELECT id FROM ' . Tables::IMPORT_SOURCE . ' WHERE publisher_id=? ORDER BY id FOR UPDATE',
            [$publisher],
        );
        if ([] === $sources) {
            return;
        }
        foreach ([Tables::IMPORT_RUN, Tables::EXTERNAL_IDENTITY] as $table) {
            $this->connection->executeStatement(
                'DELETE FROM ' . $table . ' WHERE import_source_id IN (?)',
                [$sources],
                [ArrayParameterType::STRING],
            );
        }
        $this->connection->delete(Tables::IMPORT_SOURCE, ['publisher_id' => $publisher]);
    }

    /** The caller holds the exclusive publisher row, fencing source and FK child creation.
     * @param list<string> $publications
     */
    public function publisherSupported(string $publisher, array $publications): bool
    {
        if (!$this->knownReferences()) {
            return false;
        }
        $sources = $this->connection->fetchFirstColumn(
            'SELECT id FROM ' . Tables::IMPORT_SOURCE . ' WHERE publisher_id=? ORDER BY id FOR UPDATE',
            [$publisher],
        );
        if ([] === $sources) {
            return true;
        }
        foreach ([Tables::EXTERNAL_IDENTITY, Tables::IMPORT_RUN] as $table) {
            $this->connection
                ->executeQuery(
                    'SELECT id FROM ' . $table . ' WHERE import_source_id IN (?) ORDER BY id FOR UPDATE',
                    [$sources],
                    [ArrayParameterType::STRING],
                )->free();
        }

        return $this->activeTargetsSupported($publisher, $sources, $publications);
    }

    /** Refuse both restrictive and cascading unknown incoming graphs, including composite FKs. */
    private function knownReferences(): bool
    {
        $metadata = $this->operationScope->current();
        $key = 'import';
        if (null !== $metadata && array_key_exists($key, $metadata->referenceSchemas)) {
            return $metadata->referenceSchemas[$key];
        }
        $supported = $this->knownReferencesSchema();
        if (null !== $metadata) {
            $metadata->referenceSchemas[$key] = $supported;
        }

        return $supported;
    }

    private function knownReferencesSchema(): bool
    {
        $allowed = [
            Tables::EXTERNAL_IDENTITY . '.import_source_id:' . Tables::IMPORT_SOURCE . '.id:RESTRICT',
            Tables::IMPORT_RUN . '.import_source_id:' . Tables::IMPORT_SOURCE . '.id:RESTRICT',
        ];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT k.TABLE_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE,r.UPDATE_RULE,(k.TABLE_SCHEMA=DATABASE()) local_table
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
            WHERE k.REFERENCED_TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IN(\'' . Tables::IMPORT_SOURCE
            . '\',\'' . Tables::EXTERNAL_IDENTITY . '\',\'' . Tables::IMPORT_RUN . '\')
            ORDER BY k.TABLE_NAME,k.CONSTRAINT_NAME,k.ORDINAL_POSITION LIMIT 33',
        );
        if (\count($rows) > 32) {
            return false;
        }
        foreach ($rows as $row) {
            $signature = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'] . ':' . $row['REFERENCED_TABLE_NAME'] . '.'
                . $row['REFERENCED_COLUMN_NAME'] . ':' . $row['DELETE_RULE'];
            if (1 !== (int) $row['local_table'] || !\in_array($row['UPDATE_RULE'], ['NO ACTION', 'RESTRICT'], true)
                || !\in_array($signature, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $sources
     * @param list<string> $publications
     */
    private function activeTargetsSupported(string $publisher, array $sources, array $publications): bool
    {
        $sql = ('SELECT e.id FROM ' . Tables::EXTERNAL_IDENTITY . ' e LEFT JOIN ' . Tables::PUBLICATION
            . ' p ON p.id=e.publication_id WHERE e.import_source_id IN (?) AND e.publication_id IS NOT NULL');
        $parameters = [$sources];
        $types = [ArrayParameterType::STRING];
        if ([] !== $publications) {
            $sql .= ' AND (p.id IS NULL OR p.publisher_id<>? OR e.target_uuid<>p.public_uuid OR e.publication_id NOT IN (?))';
            $parameters[] = $publisher;
            $parameters[] = $publications;
            $types[] = ParameterType::STRING;
            $types[] = ArrayParameterType::STRING;
        }

        return false === $this->connection->fetchOne($sql . ' LIMIT 1 FOR UPDATE', $parameters, $types);
    }
}

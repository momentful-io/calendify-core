<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** SQL/data access only; caller owns the operation and transaction.
 * @internal
 */
final readonly class ReferenceQueries
{
    public function __construct(private Connection $connection) {}

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, string>
     */
    public function ownedPublications(array $source): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT p.id,p.public_uuid FROM ' . Tables::EXTERNAL_IDENTITY . ' e JOIN ' . Tables::PUBLICATION
            . ' p ON p.id=e.publication_id WHERE e.import_source_id=? LIMIT 10001',
            [$source['id']],
        );
        if (\count($rows) > 10000) {
            throw new OperationFailed('import.reconciliation_bounds');
        }
        $result = [];
        foreach ($rows as $row) {
            $result[(string) Identity::fromBytes((string) $row['public_uuid'])] = (string) $row['id'];
        }

        return $result;
    }

    /**
     * @param list<string> $targets
     *
     * @return array{parents: list<string>, clearMain: list<string>}
     */
    public function relatedReferences(array $targets, bool $current): array
    {
        if ([] === $targets) {
            return ['parents' => [], 'clearMain' => []];
        }
        $slots = implode(',', array_fill(0, \count($targets), '?'));
        $lock = $current ? ' ' . ReaderConnection::shareLock($this->connection) . '' : '';
        $parents = $this->connection->fetchFirstColumn(
            ('SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM . ' WHERE child_id IN (') . $slots
            . ') AND collection_id NOT IN (' . $slots . ') LIMIT 100001' . $lock,
            [...$targets, ...$targets],
        );
        $main = $this->connection->fetchFirstColumn(
            ('SELECT id FROM ' . Tables::PUBLICATION . ' WHERE main_collection_id IN (') . $slots . ') AND id NOT IN ('
            . $slots . ') LIMIT 100001' . $lock,
            [...$targets, ...$targets],
        );
        if (\count($parents) + \count($main) > 100000) {
            throw new OperationFailed('import.reconciliation_bounds');
        }

        return ['parents' => array_map(strval(...), $parents), 'clearMain' => array_map(strval(...), $main)];
    }

    /**
     * @param list<string> $internal
     *
     * @return list<string>
     */
    public function publicUuids(array $internal): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($internal)), 500) as $chunk) {
            $values = $this->connection->fetchFirstColumn(
                ('SELECT public_uuid FROM ' . Tables::PUBLICATION . ' WHERE id IN (') . implode(
                    ',',
                    array_fill(0, \count($chunk), '?'),
                ) . ')',
                $chunk,
            );
            foreach ($values as $value) {
                $result[] = (string) Identity::fromBytes((string) $value);
            }
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function ownedPlacements(string $source, string $child, bool $current): array
    {
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT item.public_uuid,item.collection_id,item.position FROM ' . Tables::COLLECTION_ITEM
                . ' item WHERE item.child_id=? AND EXISTS(SELECT 1 FROM ' . Tables::EXTERNAL_IDENTITY
                . ' mapped WHERE mapped.import_source_id=? AND mapped.publication_id=item.collection_id) ORDER BY item.id LIMIT 1001')
            . ($current ? ' ' . ReaderConnection::shareLock($this->connection) . '' : ''),
            [$child, $source],
        );
        if (\count($rows) > 1000) {
            throw new OperationFailed(
                'import.graph_bounds',
                failureKind: FailureKind::InvalidInput,
                failureCode: 'request.invalid',
            );
        }

        return $rows;
    }

    /** Discovery is rechecked under the complete publication lock union before reuse.
     * @param list<string> $children
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public function ownedPlacementBatch(string $source, array $children, bool $current): array
    {
        $grouped = array_fill_keys($children, []);
        foreach (array_chunk($children, 500) as $chunk) {
            $rows = $this->connection
                ->executeQuery(
                    ('SELECT item.public_uuid,item.child_id,item.collection_id,item.position,p.public_uuid parent_uuid
                FROM ' . Tables::COLLECTION_ITEM . ' item JOIN ' . Tables::PUBLICATION . ' p ON p.id=item.collection_id WHERE item.child_id IN (?)
                AND EXISTS(SELECT 1 FROM ' . Tables::EXTERNAL_IDENTITY . ' mapped WHERE mapped.import_source_id=? AND mapped.publication_id=item.collection_id)
                ORDER BY item.child_id,item.id') . ($current ? ' ' . ReaderConnection::shareLock($this->connection)
                        : ''),
                    [$chunk, $source],
                    [ArrayParameterType::STRING, ParameterType::STRING],
                )->iterateAssociative();
            foreach ($rows as $row) {
                $grouped[$row['child_id']][] = $row;
                if (\count($grouped[$row['child_id']]) > 1000) {
                    throw new OperationFailed(
                        'import.graph_bounds',
                        failureKind: FailureKind::InvalidInput,
                        failureCode: 'request.invalid',
                    );
                }
            }
        }

        return $grouped;
    }

    /**
     * @param array<string,mixed> $source
     * @param list<string> $targets
     */
    public function retireMappings(DateTimeImmutable $now, array $source, array $targets): int|string
    {
        $slots = $this->slots($targets);

        return $this->connection->executeStatement(
            ('UPDATE ' . Tables::EXTERNAL_IDENTITY
                . ' SET publication_id=NULL,retired_at=? WHERE import_source_id=? AND publication_id IN (') . $slots
            . ')',
            [
                $now
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                $source['id'],
                ...$targets,
            ],
        );
    }

    /** @param list<string> $ids */
    private function slots(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    /**
     * @param array<string,mixed> $source
     */
    public function survivingMapping(array $source, string $internal): mixed
    {
        return $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::EXTERNAL_IDENTITY
            . ' WHERE import_source_id=? AND publication_id=? LIMIT 1 FOR UPDATE',
            [$source['id'], $internal],
        );
    }

    public function survivingVersion(string $internal): mixed
    {
        return $this->connection->fetchOne('SELECT version FROM ' . Tables::PUBLICATION . ' WHERE id=?', [$internal]);
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Concrete SQL/data access; the Application caller owns policy and transaction ordering.
 * @internal
 */
final readonly class IdentityQueries
{
    public function __construct(private Connection $connection) {}

    /** Already admitted/locked content only. Conflicting aliases never silently pick a UID.
     * @param list<string> $contents
     *
     * @return array<string,string>
     */
    public function feedUids(array $contents): array
    {
        if ([] === $contents) {
            return [];
        }
        $result = [];
        foreach (
            $this->connection
                ->executeQuery(
                    ('SELECT publication_id,feed_uid FROM ' . Tables::EXTERNAL_IDENTITY
                        . ' WHERE publication_id IN (?) AND feed_uid IS NOT NULL ORDER BY publication_id,id ')
                    . ReaderConnection::shareLock($this->connection) . '',
                    [$contents],
                    [ArrayParameterType::STRING],
                )->iterateAssociative() as $row
        ) {
            $key = 'p' . $row['publication_id'];
            if (isset($result[$key]) && $result[$key] !== $row['feed_uid']) {
                throw new OperationFailed(
                    'export.conflicting_imported_uid',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            $result[$key] = (string) $row['feed_uid'];
        }

        return $result;
    }

    /**
     * @return array<string,mixed>|false
     */
    public function mapping(ExternalKey $key, Identity $sourceId): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT * FROM ' . Tables::EXTERNAL_IDENTITY . ' WHERE scope_hash=? FOR UPDATE',
            [$key->hash($sourceId)],
            [ParameterType::BINARY],
        );
    }

    /** @param non-empty-list<string> $hashes Raw binary source-key hashes
     * @return list<array<string,mixed>>
     */
    public function mappings(array $hashes): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . Tables::EXTERNAL_IDENTITY . ' WHERE scope_hash IN (?) ORDER BY scope_hash FOR UPDATE',
            [$hashes],
            [ArrayParameterType::BINARY],
        );
    }

    /**
     * @param array<string,mixed> $source
     *
     * @return list<array<string,mixed>>
     */
    public function aliasBaselines(array $source, string $publication): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT target_uuid,last_source_hash,last_target_version,feed_uid,publication_id FROM '
            . Tables::EXTERNAL_IDENTITY
            . ' WHERE import_source_id=? AND publication_id=? ORDER BY id LIMIT 1001 FOR UPDATE',
            [$source['id'], $publication],
        );
    }

    /** All aliases of the already locked targets; Core validates each complete group.
     * @param array<string,mixed> $source
     * @param non-empty-list<string> $ids
     *
     * @return iterable<array<string,mixed>>
     */
    public function baselineBatch(array $source, array $ids): iterable
    {
        return $this->connection
            ->executeQuery(
                'SELECT publication_id,target_uuid,last_source_hash,last_target_version,feed_uid
            FROM ' . Tables::EXTERNAL_IDENTITY
                . ' WHERE import_source_id=? AND publication_id IN (?) ORDER BY publication_id,id FOR UPDATE',
                [$source['id'], $ids],
                [ParameterType::STRING, ArrayParameterType::STRING],
            )->iterateAssociative();
    }

    /**
     * @param array<string,mixed> $source
     */
    public function aliasCount(array $source, string $publication): mixed
    {
        return $this->connection->fetchOne(
            ('SELECT COUNT(*) FROM ' . Tables::EXTERNAL_IDENTITY . ' WHERE import_source_id=? AND publication_id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$source['id'], $publication],
        );
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,mixed> $baseline
     */
    public function insertMapping(
        string $publication,
        array $source,
        Identity $target,
        ExternalKey $key,
        Identity $sourceId,
        array $baseline,
    ): int|string {
        return $this->connection->insert(
            Tables::EXTERNAL_IDENTITY,
            [
                'public_uuid' => Identity::create()->bytes(),
                'publication_id' => $publication,
                'import_source_id' => $source['id'],
                'target_uuid' => $target->bytes(),
                'scope_hash' => $key->hash($sourceId),
                'source_tuple' => $key->document($sourceId),
                'last_source_hash' => $baseline['last_source_hash'],
                'last_target_version' => $baseline['last_target_version'],
                'feed_uid' => $baseline['feed_uid'],
            ],
            [
                'public_uuid' => ParameterType::BINARY,
                'target_uuid' => ParameterType::BINARY,
                'scope_hash' => ParameterType::BINARY,
                'last_source_hash' => ParameterType::BINARY,
            ],
        );
    }

    /**
     * @param array<string,mixed> $source
     */
    public function advanceAliases(
        string $sourceHash,
        string $version,
        ?string $feedUid,
        array $source,
        string $publication,
    ): int|string {
        return $this->connection->update(
            Tables::EXTERNAL_IDENTITY,
            ['last_source_hash' => $sourceHash, 'last_target_version' => $version, 'feed_uid' => $feedUid],
            ['import_source_id' => $source['id'], 'publication_id' => $publication],
            ['last_source_hash' => ParameterType::BINARY],
        );
    }
}

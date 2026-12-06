<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\ErasureReferenceCursor;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Current resource, membership and association facts; no private text or account JSON.
 * @internal
 */
final readonly class ErasureResourceQueries
{
    public function __construct(private Connection $connection) {}

    /** Guard owned parents before opening the membership snapshot. Exclusive locks also fence
     * FK insertions by other editors; a shared parent lock would allow phantom new children.
     */
    public function guardSpaces(string $account): void
    {
        $this->connection->fetchFirstColumn(
            'SELECT p.id FROM ' . Tables::ACCOUNT . ' p WHERE EXISTS
            (SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER . ' m ON m.scope_id=s.id WHERE s.publisher_id=p.id AND s.resolved=1 AND m.account_id=?)
            ORDER BY p.public_uuid FOR UPDATE',
            [$account],
        );
    }

    /** Include space-owned children even when the account did not create or directly co-own them.
     * @return list<array<string,mixed>>
     */
    public function spacePage(string $account, ?ErasureReferenceCursor $after, int $limit): array
    {
        $owned = ('EXISTS (SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' os JOIN ' . Tables::OWNERSHIP_MEMBER
            . ' om ON om.scope_id=os.id WHERE os.publisher_id=%s AND os.resolved=1 AND om.account_id=?)');
        $queries = [
            ('SELECT \'publication\' kind,t.public_uuid FROM ' . Tables::PUBLICATION . ' t WHERE ') . sprintf(
                $owned,
                't.publisher_id',
            ),
            ('SELECT \'media\' kind,t.public_uuid FROM ' . Tables::MEDIA_ASSET . ' t WHERE ') . sprintf(
                $owned,
                't.publisher_id',
            ),
            ('SELECT \'run\' kind,t.public_uuid FROM ' . Tables::COLLECTION_RUN . ' t JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=t.collection_id WHERE ') . sprintf($owned, 'p.publisher_id'),
        ];
        $kind = null === $after ? '' : $after->kind;

        return $this->connection->fetchAllAssociative(
            'SELECT * FROM (' . implode(' UNION ALL ', $queries)
            . ') refs WHERE (kind>? OR (kind=? AND public_uuid>?)) ORDER BY kind,public_uuid LIMIT ' . ($limit + 1),
            [$account, $account, $account, $kind, $kind, $after?->id->bytes() ?? str_repeat("\0", 16)],
            [
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::BINARY,
            ],
        );
    }

    /** @return array<string,mixed> */
    public function resource(OwnershipTarget $target): array
    {
        $publisher = match ($target->kind) {
            'publisher' => 't.id',
            'publication', 'media' => 't.publisher_id',
            default => 'NULL',
        };

        return $this->connection->fetchAssociative(
            'SELECT t.id,' . $publisher . ' publisher_id FROM ' . $target->table()
            . ' t WHERE t.public_uuid=? FOR UPDATE',
            [$target->id->bytes()],
            [ParameterType::BINARY],
        ) ?: throw new OperationFailed('erasure.plan_changed');
    }

    /** @return list<array<string,mixed>> */
    public function owners(?string $scope): array
    {
        $rows = null === $scope
            ? []
            : $this->connection->fetchAllAssociative(
                ('SELECT a.public_uuid FROM ' . Tables::OWNERSHIP_MEMBER . ' m JOIN ' . Tables::ACCOUNT
                    . ' a ON a.id=m.account_id WHERE m.scope_id=? ORDER BY a.public_uuid LIMIT 101 ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$scope],
            );
        if (\count($rows) > 100) {
            throw new OperationFailed('erasure.ownership_limit');
        }

        return $rows;
    }

    /** Current schema/state is required even for a retained historical media reference.
     * @return array<string,mixed>
     */
    public function media(string $asset): array
    {
        return $this->connection->fetchAssociative(
            ('SELECT state,JSON_UNQUOTE(JSON_EXTRACT(rights,\'$.schema\')) rights_schema
            FROM ' . Tables::MEDIA_ASSET . ' WHERE id=? ') . ReaderConnection::shareLock($this->connection) . '',
            [$asset],
        ) ?: throw new OperationFailed('erasure.plan_changed');
    }

    /** A retained placement is a reason to preserve bytes, never an independent media grant.
     * @param list<Identity> $deletingPublications
     */
    public function hasSurvivingMediaUse(string $asset, array $deletingPublications = []): bool
    {
        $parameters = [$asset];
        $types = [ParameterType::STRING];
        $except = '';
        if ([] !== $deletingPublications) {
            $except = ' AND p.public_uuid NOT IN (?)';
            $parameters[] = array_map(static fn(Identity $id): string => $id->bytes(), $deletingPublications);
            $types[] = ArrayParameterType::BINARY;
        }

        return false !== $this->connection->fetchOne(
            ('SELECT u.id FROM ' . Tables::MEDIA_USE . ' u JOIN ' . Tables::PUBLICATION . ' p ON p.id=u.publication_id
            WHERE u.asset_id=?') . $except . ' LIMIT 1 FOR UPDATE',
            $parameters,
            $types,
        );
    }

    /** Current reference rows in deterministic key order under the outer transaction.
     * @return iterable<array<string,mixed>>
     */
    public function references(OwnershipTarget $target, string $internal): iterable
    {
        $queries = match ($target->kind) {
            'media' => [
                [
                    'SELECT u.public_uuid,p.public_uuid publication_uuid FROM ' . Tables::MEDIA_USE . ' u JOIN '
                    . Tables::PUBLICATION . ' p ON p.id=u.publication_id WHERE u.asset_id=? ORDER BY u.public_uuid',
                    [$internal],
                ],
                [
                    'SELECT public_uuid FROM ' . Tables::ACCOUNT . ' WHERE avatar_asset_id=? ORDER BY public_uuid',
                    [$internal],
                ],
            ],
            'run' => [
                [
                    'SELECT a.public_uuid FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' s JOIN ' . Tables::ACCOUNT
                    . ' a ON a.id=s.account_id WHERE s.run_id=? ORDER BY a.public_uuid',
                    [$internal],
                ],
                [
                    'SELECT a.public_uuid FROM ' . Tables::PERSONAL_SELECTION . ' s JOIN ' . Tables::ACCOUNT
                    . ' a ON a.id=s.account_id WHERE s.run_id=? ORDER BY a.public_uuid,s.target_key,s.kind',
                    [$internal],
                ],
            ],
            default => [],
        };
        foreach ($queries as $group => [$sql, $parameters]) {
            foreach (
                $this->connection->iterateAssociative(
                    $sql . ' ' . ReaderConnection::shareLock($this->connection) . '',
                    $parameters,
                ) as $row
            ) {
                yield ['group' => $group, ...$row];
            }
        }
    }
}

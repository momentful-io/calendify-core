<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Directed relation SQL only; callers own admission, policy and the transaction.
 * @internal
 */
final readonly class EventRelationQueries
{
    public function __construct(private Connection $connection) {}

    /** @return list<array<string,mixed>> */
    public function outgoing(string $source): array
    {
        return $this->connection->fetchAllAssociative(
            ('SELECT l.to_id,l.relation_key,l.settings,p.public_uuid
            FROM ' . Tables::PUBLICATION_LINK . ' l JOIN ' . Tables::PUBLICATION . ' p ON p.id=l.to_id WHERE l.from_id=? AND l.relation_key IN (\'follow-up\',\'substitute\')
            ORDER BY p.public_uuid,l.relation_key LIMIT 201 ') . ReaderConnection::shareLock($this->connection) . '',
            [$source],
        );
    }

    /** @param list<string> $contents
     * @return list<array<string,mixed>> Only authored starts; no text or complete rule parameters
     */
    public function starts(array $contents): array
    {
        if ([] === $contents) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT content_id,provider_key,shape,start_date,end_date,start_utc,end_utc,timezone
            FROM ' . Tables::TIME_RULE . ' WHERE content_id IN (?) ORDER BY content_id,id LIMIT ') . (\count($contents)
                + 1) . ' ' . ReaderConnection::shareLock($this->connection) . '',
            [$contents],
            [ArrayParameterType::STRING],
        );
    }

    /** @param list<string> $contents Admitted identity keys only
     * @return array<string,array{owned:bool,main:?string}>
     */
    public function eligibility(array $contents, string $account): array
    {
        if ([] === $contents) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT p.id,p.main_collection_id,(' . $this->ownership() . (') owned FROM ' . Tables::PUBLICATION
                . ' p WHERE p.id IN (:ids) ORDER BY p.public_uuid ') . ReaderConnection::shareLock($this->connection)
            . '',
            ['account' => $account, 'ids' => $contents],
            ['ids' => ArrayParameterType::STRING],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['id']] = [
                'owned' => 1 === (int) $row['owned'],
                'main' => null === $row['main_collection_id'] ? null : (string) $row['main_collection_id'],
            ];
        }

        return $result;
    }

    private function ownership(): string
    {
        return ('(SELECT resolved FROM ' . Tables::OWNERSHIP_SCOPE
                . ' resource_scope WHERE resource_scope.publication_id=p.id ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . (')=1
            AND (EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' owned_scope JOIN ' . Tables::OWNERSHIP_MEMBER . ' owner ON owner.scope_id=owned_scope.id
                WHERE owned_scope.publication_id=p.id AND owned_scope.resolved=1 AND owner.account_id=:account ')
            . ReaderConnection::shareLock($this->connection) . (')
            OR EXISTS(SELECT 1 FROM ' . Tables::OWNERSHIP_SCOPE . ' owned_scope JOIN ' . Tables::OWNERSHIP_MEMBER . ' owner ON owner.scope_id=owned_scope.id
                WHERE owned_scope.publisher_id=p.publisher_id AND owned_scope.resolved=1 AND owner.account_id=:account ')
            . ReaderConnection::shareLock($this->connection) . '))';
    }

    /** @param list<string> $targets */
    public function replace(string $source, string $kind, array $targets, string $settings): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . Tables::PUBLICATION_LINK . ' WHERE from_id=? AND relation_key=?',
            [$source, $kind],
        );
        if ([] === $targets) {
            return;
        }
        $parameters = [];
        foreach ($targets as $target) {
            array_push($parameters, $source, $target, $kind, $settings);
        }
        $this->connection->executeStatement(
            ('INSERT INTO ' . Tables::PUBLICATION_LINK . '(from_id,to_id,relation_key,settings) VALUES ') . implode(
                ',',
                array_fill(0, \count($targets), '(?,?,?,?)'),
            ),
            $parameters,
        );
    }

    /** @param list<string> $contents
     * @return list<array<string,mixed>>
     */
    public function incident(array $contents): array
    {
        if ([] === $contents) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            ('SELECT from_id,to_id,relation_key FROM ' . Tables::PUBLICATION_LINK . '
            WHERE (from_id IN (?) OR to_id IN (?)) AND relation_key IN (\'follow-up\',\'substitute\') ORDER BY from_id,to_id,relation_key LIMIT 1001 ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$contents, $contents],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    /** @param list<string> $targets
     * @return list<string> Surviving source keys only; no text, account or payload
     */
    public function sourcesForTargets(array $targets): array
    {
        return array_map(
            'strval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT p.id,p.public_uuid FROM ' . Tables::PUBLICATION_LINK . ' l JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=l.from_id
            WHERE l.to_id IN (?) AND l.from_id NOT IN (?) AND l.relation_key IN (\'follow-up\',\'substitute\') ORDER BY p.public_uuid FOR UPDATE',
                [$targets, $targets],
                [ArrayParameterType::STRING, ArrayParameterType::STRING],
            ),
        );
    }

    /** Unknown/extension relation kinds remain restrictive until their lifecycle is supported.
     * @param list<string> $targets
     */
    public function removeForPublications(array $targets): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . Tables::PUBLICATION_LINK
            . ' WHERE (from_id IN (?) OR to_id IN (?)) AND relation_key IN (\'follow-up\',\'substitute\')',
            [$targets, $targets],
            [ArrayParameterType::STRING, ArrayParameterType::STRING],
        );
    }
}

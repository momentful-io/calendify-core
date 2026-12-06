<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Final SQL payload removal; the application requires a confirmed, disabled, reconciled account.
 * @internal
 */
final readonly class ErasureAccountQueries
{
    public function __construct(
        private Connection $connection,
        private ErasureRunQueries $erasureRunQueries,
        private ErasureResourceQueries $erasureResourceQueries,
    ) {}

    /** @return array<string,mixed>|false */
    public function account(Identity $id): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT id,kind,state FROM ' . Tables::ACCOUNT . ' WHERE public_uuid=? FOR UPDATE',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function owns(string $account): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT scope_id FROM ' . Tables::OWNERSHIP_MEMBER . ' WHERE account_id=? LIMIT 1 FOR UPDATE',
            [$account],
        );
    }

    /** Confirmed plan's shared ownership release; selected resources stay owned until their
     * guarded deletion after durable intent in this same outer transaction.
     *
     * @param list<Identity> $deletePublishers Previously validated current sole-publisher choices
     * @param list<Identity> $deletePublications Previously validated current sole-publication choices
     * @param list<Identity> $deleteMedia Previously validated current sole-media choices
     * @param list<Identity> $deleteRuns Previously validated current sole-run choices
     */
    public function releaseShared(
        string $account,
        array $deletePublishers = [],
        array $deletePublications = [],
        array $deleteMedia = [],
        array $deleteRuns = [],
    ): void {
        $except = '';
        $parameters = [$account];
        $types = [ParameterType::STRING];
        foreach (
            [
                ['publisher_id', Tables::ACCOUNT, $deletePublishers],
                ['publication_id', Tables::PUBLICATION, $deletePublications],
                ['media_asset_id', Tables::MEDIA_ASSET, $deleteMedia],
                ['collection_run_id', Tables::COLLECTION_RUN, $deleteRuns],
            ] as [$column, $table, $ids]
        ) {
            if ([] !== $ids) {
                $except .= ' AND (s.' . $column . ' IS NULL OR s.' . $column . ' NOT IN (SELECT id FROM ' . $table
                    . ' WHERE public_uuid IN (?)))';
                $parameters[] = array_map(static fn(Identity $id): string => $id->bytes(), $ids);
                $types[] = ArrayParameterType::BINARY;
            }
        }
        $rows = $this->connection->fetchAllAssociative(
            ('SELECT s.id,s.resolved,s.publication_id,s.media_asset_id,s.collection_run_id FROM '
                . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE m.account_id=?') . $except . ' ORDER BY s.id FOR UPDATE',
            $parameters,
            $types,
        );
        foreach ($rows as $row) {
            if (1 !== (int) $row['resolved'] || !$this->survivingOwner($row, $account, $deletePublications)) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
            $this->connection->executeStatement(
                'UPDATE ' . Tables::OWNERSHIP_SCOPE . ' SET version=version+1 WHERE id=?',
                [$row['id']],
            );
            $this->connection->delete(Tables::OWNERSHIP_MEMBER, ['scope_id' => $row['id'], 'account_id' => $account]);
        }
    }

    /** Same established publisher-space custody as normal ownership leaving; editor grants never count.
     * @param array<string,mixed> $scope
     * @param list<Identity> $deletingPublications
     */
    private function survivingOwner(array $scope, string $account, array $deletingPublications = []): bool
    {
        if (false !== $this->connection->fetchOne(
            'SELECT account_id FROM ' . Tables::OWNERSHIP_MEMBER
            . ' WHERE scope_id=? AND account_id<>? LIMIT 1 FOR UPDATE',
            [$scope['id'], $account],
        )) {
            return true;
        }
        if (null !== $scope['collection_run_id']) {
            return $this->erasureRunQueries->otherAssociation((string) $scope['collection_run_id'], $account);
        }
        if (null === $scope['publication_id'] && null === $scope['media_asset_id']) {
            return false;
        }

        return $this->resourceSurvives($scope, $account, $deletingPublications);
    }

    /** Publisher custody or a retained personal-media use; no original-use grant is created.
     * @param array<string,mixed> $scope
     * @param list<Identity> $deletingPublications
     */
    private function resourceSurvives(array $scope, string $account, array $deletingPublications): bool
    {
        $publication = null !== $scope['publication_id'];
        $publisher = $this->connection->fetchOne(
            'SELECT publisher_id FROM ' . ($publication ? Tables::PUBLICATION : Tables::MEDIA_ASSET) . ' WHERE id=? '
            . ReaderConnection::shareLock($this->connection) . '',
            [$scope[$publication ? 'publication_id' : 'media_asset_id']],
        );

        if (null !== $publisher && false !== $publisher) {
            return false !== $this->connection->fetchOne(
                ('SELECT m.account_id FROM ' . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER . ' m ON m.scope_id=s.id
                WHERE s.publisher_id=? AND s.resolved=1 AND m.account_id<>? LIMIT 1 ') . ReaderConnection::shareLock(
                    $this->connection,
                ) . '',
                [$publisher, $account],
            );
        }

        return !$publication && null === $publisher
            && $this->erasureResourceQueries->hasSurvivingMediaUse(
                (string) $scope['media_asset_id'],
                $deletingPublications,
            );
    }

    public function originalWork(string $account, Identity $uuid): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::MEDIA_ASSET . ' WHERE uploaded_by=? OR
            (JSON_UNQUOTE(JSON_EXTRACT(rights,\'$.schema\'))=\'urn:calendify:payload:media-rights:1\' AND JSON_UNQUOTE(JSON_EXTRACT(rights,\'$.data.confirmedBy\'))=?) LIMIT 1 FOR UPDATE',
            [$account, (string) $uuid],
        );
    }

    public function uploadedOriginals(string $account): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM ' . Tables::MEDIA_ASSET . ' WHERE uploaded_by=? LIMIT 1 FOR UPDATE',
            [$account],
        );
    }

    public function unresolved(string $account): bool
    {
        $queries = [
            ('SELECT p.id FROM ' . Tables::ACCOUNT
                . ' p WHERE p.kind=\'managed\' AND p.created_by=? AND NOT EXISTS (SELECT 1 FROM '
                . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=p.id AND s.resolved=1) LIMIT 1 FOR UPDATE') => [$account],
            ('SELECT p.id FROM ' . Tables::COLLECTION_RUN . ' p WHERE p.created_by=? AND NOT EXISTS (SELECT 1 FROM '
                . Tables::OWNERSHIP_SCOPE
                . ' s WHERE s.collection_run_id=p.id AND s.resolved=1) LIMIT 1 FOR UPDATE') => [$account],
            ('SELECT r.id FROM ' . Tables::ROLE_ASSIGNMENT
                . ' r WHERE r.account_id=? AND r.publisher_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM '
                . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=r.publisher_id AND s.resolved=1) LIMIT 1 FOR UPDATE') => [$account],
            ('SELECT r.id FROM ' . Tables::ROLE_ASSIGNMENT . ' r JOIN ' . Tables::PUBLICATION
                . ' p ON p.id=r.publication_id WHERE r.account_id=? AND (NOT EXISTS (SELECT 1 FROM '
                . Tables::OWNERSHIP_SCOPE
                . ' s WHERE s.publication_id=p.id AND s.resolved=1) OR NOT EXISTS (SELECT 1 FROM '
                . Tables::OWNERSHIP_SCOPE . ' s JOIN ' . Tables::OWNERSHIP_MEMBER
                . ' m ON m.scope_id=s.id WHERE s.publisher_id=p.publisher_id AND s.resolved=1)) LIMIT 1 FOR UPDATE') => [$account],
        ];
        foreach ($queries as $sql => $parameters) {
            if (false !== $this->connection->fetchOne($sql, $parameters)) {
                return true;
            }
        }

        return false;
    }

    public function remove(string $account): void
    {
        // Account FK cascades remove profile/preferences, identity, actions/families, credentials,
        // social links, private marks/subscriptions, grants, requests and offers.
        // Historical creator/reviewer FKs become NULL; surviving resources remain intact.
        $this->connection->delete(Tables::ACCOUNT, ['id' => $account]);
    }
}

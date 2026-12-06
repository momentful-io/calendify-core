<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Persistence;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Module\Publishing\Persistence\MasterReferenceQueries;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/** The supported connection factory supplies immutable trusted retention configuration.
 * @internal
 */
final readonly class RetentionQueries
{
    public function __construct(
        private Connection $connection,
        private RetentionPolicy $retentionPolicy,
        private MasterReferenceQueries $masterReferenceQueries,
    ) {}

    public function policy(): RetentionPolicy
    {
        return $this->retentionPolicy;
    }

    /** @return array{deleted:int,complete:bool} */
    public function purgeOwnershipOffers(DateTimeImmutable $now, int $limit): array
    {
        if ($this->masterReferenceQueries->hasIncoming(Tables::OWNERSHIP_OFFER)) {
            throw new OperationFailed('retention.ownership_offer_references_require_resolution');
        }
        $values = [$now->format('Y-m-d H:i:s.u')];
        $deleted = $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::OWNERSHIP_OFFER . ' WHERE expires_at<=? ORDER BY expires_at,id LIMIT ') . $limit,
            $values,
        );
        $remaining = false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::OWNERSHIP_OFFER . ' WHERE expires_at<=? ORDER BY expires_at,id LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            $values,
        );

        return ['deleted' => (int) $deleted, 'complete' => !$remaining];
    }

    /** @return array{deleted:int,complete:bool} */
    public function purgeProviderProofs(DateTimeImmutable $now, int $limit): array
    {
        $values = [$now->format('Y-m-d H:i:s.u')];
        $deleted = $this->connection->executeStatement(
            ('DELETE FROM ' . Tables::ACCOUNT_ACTION
                . ' WHERE kind=\'social-proof\' AND expires_at<=? ORDER BY id LIMIT ') . $limit,
            $values,
        );
        $remaining = false !== $this->connection->fetchOne(
            ('SELECT id FROM ' . Tables::ACCOUNT_ACTION . ' WHERE kind=\'social-proof\' AND expires_at<=? LIMIT 1 ')
            . ReaderConnection::shareLock($this->connection) . '',
            $values,
        );

        return ['deleted' => (int) $deleted, 'complete' => !$remaining];
    }
}

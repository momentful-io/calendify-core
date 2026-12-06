<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Persistence;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use LogicException;

/** Direct follows share association storage with runs, without occurrence-target hashes.
 * @internal
 */
final readonly class PersonalSubscriptionStore
{
    public function __construct(private Connection $connection) {}

    public function follows(string $account, string $collection): bool
    {
        return 'active' === $this->connection->fetchOne(
            ('SELECT state FROM ' . Tables::COLLECTION_SUBSCRIPTION . ' WHERE account_id=? AND collection_id=? ')
            . ReaderConnection::shareLock($this->connection) . '',
            [$account, $collection],
        );
    }

    public function follow(string $account, string $collection, bool $enabled, DateTimeImmutable $now): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        if (!$enabled) {
            $this->connection->delete(
                Tables::COLLECTION_SUBSCRIPTION,
                ['account_id' => $account, 'collection_id' => $collection],
            );

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO ' . Tables::COLLECTION_SUBSCRIPTION . '(account_id,collection_id,state,created_at)
            VALUES(?,?,\'active\',?) ON DUPLICATE KEY UPDATE state=\'active\'',
            [$account, $collection, $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')],
        );
    }
}

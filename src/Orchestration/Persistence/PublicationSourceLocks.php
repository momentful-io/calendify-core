<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration\Persistence;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\SourceLockSetChanged;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Collection revision locks precede a source-changing content edit's publication lock.
 * The caller still admits the current actor, target, fields and expected version.
 *
 * @internal
 */
final readonly class PublicationSourceLocks
{
    public function __construct(private Connection $connection) {}

    /** @return array{content:string,roots:list<string>}|null */
    public function acquire(Identity $id): ?array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id FROM ' . Tables::PUBLICATION . ' WHERE public_uuid=? AND kind=\'content\'',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
        if (false === $row) {
            return null;
        }
        $roots = array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM
                . ' WHERE child_id=? ORDER BY collection_id',
                [$row['id']],
            ),
        );
        if ([] !== $roots) {
            // Parent edits lock their publication before their collection. Keep that
            // order, then acquire the same revisions that invalidation will update.
            $this->connection->fetchFirstColumn(
                ('SELECT id FROM ' . Tables::PUBLICATION . ' WHERE id IN (?) ORDER BY id ')
                . ReaderConnection::shareLock($this->connection) . '',
                [$roots],
                [ArrayParameterType::STRING],
            );
            $this->connection->fetchFirstColumn(
                'SELECT id FROM ' . Tables::COLLECTION . ' WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$roots],
                [ArrayParameterType::STRING],
            );
        }

        return ['content' => (string) $row['id'], 'roots' => $roots];
    }

    /** Caller now holds the target publication write lock. A newly attached parent
     * must not introduce an unacquired revision lock later in this transaction.
     *
     * @param array{content:string,roots:list<string>}|null $captured
     */
    public function validate(?array $captured): void
    {
        if (null === $captured) {
            return;
        }
        $current = array_map(
            strval(...),
            $this->connection->fetchFirstColumn(
                ('SELECT DISTINCT collection_id FROM ' . Tables::COLLECTION_ITEM
                    . ' WHERE child_id=? ORDER BY collection_id ') . ReaderConnection::shareLock($this->connection)
                . '',
                [$captured['content']],
            ),
        );
        if ($current !== $captured['roots']) {
            throw new SourceLockSetChanged();
        }
    }
}

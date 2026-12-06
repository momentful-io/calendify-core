<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\Media\OriginalStorage;
use Calendify\Core\Module\Privacy\Persistence\ErasureMediaQueries;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Doctrine\DBAL\Connection;
use LogicException;

/** One idempotent physical deletion inside the cleanup coordinator's non-retried transaction.
 * @internal
 */
final readonly class ErasureMediaFileDeletion
{
    public function __construct(
        private Connection $connection,
        private OriginalStorage $storage,
        private ErasureMediaQueries $erasureMediaQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
    ) {}

    public function one(?Identity $subject): bool
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $queries = $this->erasureMediaQueries;
        $work = $queries->next($subject);
        if (false === $work) {
            return false;
        }
        if (!$this->deletionReferenceQueries->media() || !$queries->unused((string) $work['asset_id'])
            || !$this->matches($work)) {
            throw new OperationFailed('erasure.media_deletion_conflict');
        }
        $this->storage->remove((string) $work['expected_key']);
        $queries->complete($work);

        return true;
    }

    /** @param array<string,mixed> $work */
    private function matches(array $work): bool
    {
        return $work['asset_uuid'] === $work['public_uuid'] && $work['expected_key'] === $work['storage_key']
            && (string) $work['asset_version'] === (string) $work['version']
            && 'deleting' === $work['state']
            && 1 === (int) $work['privacy_required']
            && null === $work['publisher_id']
            && null === $work['uploaded_by'];
    }
}

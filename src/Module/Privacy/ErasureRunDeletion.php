<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Persistence\ErasureRunQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use DateTimeImmutable;

/** Current sole-run consent, retained-association admission and guarded private-run cleanup.
 * @internal
 */
final readonly class ErasureRunDeletion
{
    public function __construct(
        private OperationLog $operationLog,
        private ErasureRunQueries $erasureRunQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
    ) {}

    /** Check every current run page before destructive account effects. */
    public function preflight(string $account): void
    {
        $queries = $this->erasureRunQueries;
        $after = '0';
        do {
            $candidates = $queries->candidatePage($account, $after);
            if ([] !== $candidates) {
                $after = (string) end($candidates);
            }
            if ([] !== $queries->removable($candidates, $account) && !$this->deletionReferenceQueries->runs()) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
        } while (100 === count($candidates));
    }

    /** @param list<OwnershipTarget> $resources */
    public function apply(Identity $subject, array $resources, DateTimeImmutable $now): void
    {
        $ids = $this->selected($subject, $resources);
        if ([] === $ids) {
            return;
        }
        $queries = $this->erasureRunQueries;
        $account = $queries->account($subject);
        if (false === $account) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        $queries->removeOwnAssociations($ids, $account);
        $queries->erase($ids);
        $this->operationLog->record('run.erased', 'success', $now);
    }

    /** @param list<OwnershipTarget> $resources
     * @return list<string>
     */
    public function selected(Identity $subject, array $resources): array
    {
        $queries = $this->erasureRunQueries;
        $ids = [];
        foreach ($resources as $resource) {
            if ('run' !== $resource->kind || false === $queries->resource($resource->id)) {
                continue;
            }
            $row = $this->current($subject, $resource->id);
            if (false === $row) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }

    /** @return array<string,mixed>|false */
    public function current(Identity $subject, Identity $id): array|false
    {
        $queries = $this->erasureRunQueries;
        $run = $queries->resource($id);
        $account = $queries->account($subject);
        if (false === $run || false === $account || !$this->deletionReferenceQueries->runs()) {
            return false;
        }

        return $queries->soleOwner((string) $run['id'], $subject)
        && !$queries->otherAssociation(
            (string) $run['id'],
            $account,
        ) ? $run : false;
    }
}

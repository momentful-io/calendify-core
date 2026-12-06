<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\MediaPayloads;
use Calendify\Core\Module\Privacy\Persistence\ErasureRightsQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Psr\Clock\ClockInterface;

/** @internal Confirmed data-subject minimization, with no read/edit grant over surviving originals. */
final readonly class ErasureConfirmedRights
{
    public function __construct(
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private ErasureRightsQueries $erasureRightsQueries,
        private ErasureMediaCustody $erasureMediaCustody,
    ) {}

    public function remove(Identity $account, ?string $internal): void
    {
        $queries = $this->erasureRightsQueries;
        $rows = $queries->confirmations($account);
        if ([] === $rows) {
            return;
        }
        $payloads = new MediaPayloads();
        foreach ($rows as $row) {
            if (null !== $internal && (string) $row['uploaded_by'] === $internal) {
                throw new OperationFailed('erasure.original_cleanup_required');
            }
            if ('ready' !== $row['state'] || !$this->custody($row, $internal)) {
                throw new OperationFailed('erasure.original_or_ownership_reconciliation_required');
            }
            $rights = $payloads->eraseConfirmer((string) $row['rights'], $account);
            $version = $queries->replace((string) $row['id'], $rights);
            $this->operationLog->record(
                'media.confirmation_minimized',
                'success',
                $this->clock->now(),
                resource: Identity::fromBytes((string) $row['public_uuid']),
                resourceVersion: $version,
            );
        }
    }

    /** @param array<string,mixed> $row */
    private function custody(array $row, ?string $erased): bool
    {
        return $this->erasureMediaCustody->hasSurvivor(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['id'],
            null === $row['publisher_id'] ? null : (string) $row['publisher_id'],
            $erased,
        );
    }
}

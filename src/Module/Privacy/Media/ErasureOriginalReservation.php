<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\MediaPayloads;
use Calendify\Core\Module\Privacy\Persistence\ErasureOriginalQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;

/** Prospective normalization and current surviving custody before protected intent/file effects.
 * @internal
 */
final readonly class ErasureOriginalReservation
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private ErasureOriginalPreview $preview,
        private OperationLog $operationLog,
        private ErasureOriginalQueries $erasureOriginalQueries,
        private ErasureMediaCustody $erasureMediaCustody,
    ) {}

    /** @param list<Identity> $deleting Validated selected sole media; no privacy rewrite is needed */
    public function reserve(Identity $subject, string $account, array $deleting = []): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $queries = $this->erasureOriginalQueries;
        $after = null;
        $excluded = array_fill_keys(array_map(strval(...), $deleting), true);
        do {
            $page = $queries->uploadedPage($account, $after);
            foreach ($page as $asset) {
                $after = Identity::fromBytes((string) $asset['public_uuid']);
                if (!isset($excluded[(string) $after])) {
                    $this->one($asset, $subject, $account);
                }
            }
        } while (50 === \count($page));
    }

    /** @param array<string,mixed> $asset */
    private function one(array $asset, Identity $subject, string $account): void
    {
        $id = Identity::fromBytes((string) $asset['public_uuid']);
        if ('ready' !== $asset['state'] || null === $asset['rights'] || null === $asset['provenance']
            || !$this->erasureMediaCustody->hasSurvivor(
                $id,
                (string) $asset['id'],
                null === $asset['publisher_id'] ? null : (string) $asset['publisher_id'],
                $account,
            )) {
            throw new OperationFailed('erasure.original_or_ownership_reconciliation_required');
        }
        $payloads = new MediaPayloads();
        $payloads->assertOriginalErasureProvenance((string) $asset['provenance']);
        $rights = $payloads->eraseConfirmer((string) $asset['rights'], $subject);
        $target = $this->preview->target((string) $asset['storage_key'], (string) $asset['sha256']);
        $version = $this->erasureOriginalQueries->reserve(
            $asset,
            $subject,
            $target['digest'],
            $target['image'],
            $target['size'],
            $rights,
        );
        $this->operationLog->record(
            'media.privacy_reserved',
            'pending',
            $this->clock->now(),
            resource: $id,
            resourceVersion: $version,
        );
    }
}

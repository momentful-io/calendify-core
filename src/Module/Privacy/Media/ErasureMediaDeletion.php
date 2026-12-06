<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\MediaPayloads;
use Calendify\Core\Module\Privacy\Persistence\ErasureMediaQueries;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Psr\Clock\ClockInterface;

/** Current genuine sole-media admission and SQL-only minimal reservation after protected intent.
 * @internal
 */
final readonly class ErasureMediaDeletion
{
    public function __construct(
        private ErasureMediaQueries $erasureMediaQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
    ) {}

    /** @param list<OwnershipTarget> $resources
     * @param list<string> $publications
     *
     * @return list<string>
     */
    public function selected(Identity $subject, array $resources, array $publications): array
    {
        $ids = [];
        foreach ($resources as $resource) {
            if ('media' !== $resource->kind) {
                continue;
            }
            $queries = $this->erasureMediaQueries;
            if (false === $queries->resource($resource->id)) {
                continue;
            }
            $asset = $this->current($subject, $resource->id, $publications);
            if (false === $asset) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
            $ids[] = (string) $asset['id'];
        }

        return $ids;
    }

    /** @param list<string> $publications
     * @return array<string,mixed>|false
     */
    public function current(Identity $subject, Identity $id, array $publications): array|false
    {
        $queries = $this->erasureMediaQueries;
        $asset = $queries->resource($id);
        if (false === $asset || !$this->deletionReferenceQueries->media()) {
            return false;
        }
        if ('deleting' === $asset['state']) {
            $pending = $queries->pending((string) $asset['id'], $subject);
            if (false === $pending) {
                return false;
            }
            $asset = $queries->resource($id, true);

            return false !== $asset && $this->matches($asset, $pending) && $queries->unused((string) $asset['id'])
                ? $asset : false;
        }

        return $this->ready($queries, $asset, $subject, $publications) ? $asset : false;
    }

    /** @param array<string,mixed> $asset
     * @param array<string,mixed> $work
     */
    private function matches(array $asset, array $work): bool
    {
        return $asset['public_uuid'] === $work['asset_uuid'] && $asset['storage_key'] === $work['storage_key']
            && (string) $asset['version'] === (string) $work['asset_version']
            && null === $asset['publisher_id']
            && null === $asset['uploaded_by']
            && 1 === (int) $asset['privacy_required'];
    }

    /** @param array<string,mixed> $asset
     * @param list<string> $publications
     */
    private function ready(ErasureMediaQueries $queries, array $asset, Identity $subject, array $publications): bool
    {
        return 'ready' === $asset['state'] && $queries->soleOwner((string) $asset['id'], $subject)
            && !$queries->hasReservation((string) $asset['id'])
            && $queries->referencesSupported((string) $asset['id'], $subject, $publications);
    }

    /** Called after selected publication uses are removed, before selected publishers disappear.
     * @param list<OwnershipTarget> $resources
     */
    public function reserve(Identity $subject, array $resources, ClockInterface $clock): void
    {
        $queries = $this->erasureMediaQueries;
        $payloads = new MediaPayloads();
        foreach ($resources as $resource) {
            if ('media' !== $resource->kind || false === $queries->resource($resource->id)) {
                continue;
            }
            $asset = $this->current($subject, $resource->id, []);
            if (false === $asset) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
            if ('deleting' !== $asset['state']) {
                $asset = $queries->resource($resource->id, true)
                    ?: throw new OperationFailed(
                        'erasure.resource_reconciliation_required',
                    );
                $queries->reserve(
                    $asset,
                    $subject,
                    $payloads->encodeRights(new RightsDeclaration(), $subject, $clock->now()),
                    $payloads->uploadProvenance(),
                );
            }
        }
    }
}

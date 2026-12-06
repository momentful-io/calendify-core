<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\Persistence\ErasureImportQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasurePublicationQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasurePublisherQueries;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;

/** Erasure's genuine ownership admission, independent of ordinary editorial action grants.
 * @internal
 */
final readonly class ErasureResourceChecks
{
    public function __construct(
        private ErasurePublisherQueries $erasurePublisherQueries,
        private ErasurePublicationQueries $erasurePublicationQueries,
        private ErasureRunDeletion $erasureRunDeletion,
        private Media\ErasureMediaDeletion $erasureMediaDeletion,
        private DeletionQueries $deletionQueries,
        private DeletionReferenceQueries $deletionReferenceQueries,
        private ErasureImportQueries $erasureImportQueries,
    ) {}

    /** @param list<OwnershipTarget> $resources
     * @return list<string> Current selected publication internal IDs, never an adapter DTO
     */
    public function selected(Identity $subject, array $resources): array
    {
        $eligible = $this->eligible($subject);
        $ids = [];
        $publishers = [];
        foreach ($resources as $resource) {
            if ('publication' === $resource->kind) {
                if (!$this->erasurePublicationQueries->exists($resource->id)) {
                    continue;
                }
                $internal = $eligible[(string) $resource->id] ?? throw new OperationFailed(
                    'erasure.resource_reconciliation_required',
                );
                $ids[] = $internal;
            } elseif ('publisher' === $resource->kind) {
                $publishers[] = $resource->id;
            } elseif (!\in_array($resource->kind, ['media', 'run'], true)) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
        }
        $runs = $this->erasureRunDeletion->selected($subject, $resources);
        if (!$this->graph($ids, $this->publisherIds($subject, $publishers), $runs)) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }
        $media = $this->erasureMediaDeletion->selected($subject, $resources, $ids);
        $this->publishers($subject, $publishers, $ids, $media);

        return $ids;
    }

    /** @param list<Identity> $publishers
     * @param list<string> $ids
     * @param list<string> $media
     */
    private function publishers(Identity $subject, array $publishers, array $ids, array $media): void
    {
        $queries = $this->erasurePublisherQueries;
        foreach ($publishers as $publisher) {
            $row = $queries->resource($publisher);
            if (false !== $row
                && (!$this->publishingIdentityAllowed($subject, $publisher, $row)
                    || !$queries->soleOwner((string) $row['id'], $subject)
                    || !$queries->supported((string) $row['id'], $ids, $media))) {
                throw new OperationFailed('erasure.resource_reconciliation_required');
            }
        }
    }

    /** @param list<OwnershipTarget> $targets
     * @return array<string,bool>
     */
    public function supported(Identity $subject, array $targets, bool $mediaCleanup): array
    {
        $eligible = $this->eligible($subject);
        $ids = array_values($eligible);
        $spaces = array_map(static fn(OwnershipTarget $target): Identity => $target->id,
            array_values(
                array_filter($targets, static fn(OwnershipTarget $target): bool => 'publisher' === $target->kind),
            ));
        $runs = $this->runs($subject, $targets);
        $graph = $this->graph($ids, $this->publisherIds($subject, $spaces), array_values($runs));
        $media = $this->media($subject, $targets, $ids, $mediaCleanup);
        $result = [];
        foreach ($targets as $target) {
            $key = $target->kind . ':' . $target->id;
            $result[$key] = match ($target->kind) {
                'publication' => $graph && isset($eligible[(string) $target->id]),
                'publisher' => $graph && $this->publisher($subject, $target->id, $ids, array_values($media)),
                'media' => isset($media[(string) $target->id]),
                'run' => isset($runs[(string) $target->id]),
                default => false,
            };
        }

        return $result;
    }

    /** @return array<string,string> Public UUID to current internal ID */
    private function eligible(Identity $subject): array
    {
        $rows = $this->erasurePublicationQueries->eligible($subject);
        $eligible = [];
        foreach ($rows as $row) {
            $eligible[(string) Identity::fromBytes((string) $row['public_uuid'])] = (string) $row['id'];
        }

        return $eligible;
    }

    /** @param list<OwnershipTarget> $targets
     * @return array<string,string>
     */
    private function runs(Identity $subject, array $targets): array
    {
        $eligible = [];
        $runs = $this->erasureRunDeletion;
        foreach ($targets as $target) {
            if ('run' !== $target->kind) {
                continue;
            }
            $run = $runs->current($subject, $target->id);
            if (false !== $run) {
                $eligible[(string) $target->id] = (string) $run['id'];
            }
        }

        return $eligible;
    }

    /** @param list<string> $ids
     * @param list<string> $publishers
     * @param list<string> $runs
     */
    private function graph(array $ids, array $publishers, array $runs): bool
    {
        if ([] === $ids) {
            return true;
        }
        $queries = $this->deletionQueries;

        return $this->deletionReferenceQueries->publications() && !$queries->hasBlockingReferences($ids, false, $runs)
            && $this->erasureImportQueries->publicationsSupported($ids, $publishers);
    }

    /** @param list<Identity> $publishers
     * @return list<string>
     */
    private function publisherIds(Identity $subject, array $publishers): array
    {
        $queries = $this->erasurePublisherQueries;
        $ids = [];
        foreach ($publishers as $publisher) {
            $row = $queries->resource($publisher);
            if (false !== $row && $this->publishingIdentityAllowed($subject, $publisher, $row)
                && $queries->soleOwner(
                    (string) $row['id'],
                    $subject,
                )) {
                $ids[] = (string) $row['id'];
            }
        }

        return $ids;
    }

    /** Keep another human's private account outside a publishing-resource erasure.
     * @param array<string,mixed> $row
     */
    private function publishingIdentityAllowed(Identity $subject, Identity $id, array $row): bool
    {
        return 'managed' === $row['kind'] || ('user' === $row['kind'] && $id->bytes() === $subject->bytes());
    }

    /** @param list<OwnershipTarget> $targets
     * @param list<string> $publications
     *
     * @return array<string,string>
     */
    private function media(Identity $subject, array $targets, array $publications, bool $mediaCleanup): array
    {
        $eligible = [];
        if (!$mediaCleanup) {
            return $eligible;
        }
        $media = $this->erasureMediaDeletion;
        foreach ($targets as $target) {
            if ('media' !== $target->kind) {
                continue;
            }
            $asset = $media->current($subject, $target->id, $publications);
            if (false !== $asset) {
                $eligible[(string) $target->id] = (string) $asset['id'];
            }
        }

        return $eligible;
    }

    /** @param list<string> $publications
     * @param list<string> $media
     */
    private function publisher(Identity $subject, Identity $id, array $publications, array $media): bool
    {
        $queries = $this->erasurePublisherQueries;
        $row = $queries->resource($id);

        return false !== $row && $this->publishingIdentityAllowed($subject, $id, $row)
            && $queries->soleOwner(
                (string) $row['id'],
                $subject,
            )
            && $queries->supported((string) $row['id'], $publications, $media);
    }
}

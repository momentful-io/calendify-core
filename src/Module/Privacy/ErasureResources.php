<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureReferences;
use Calendify\Core\Module\Privacy\Persistence\ErasureResourceQueries;
use Doctrine\DBAL\Connection;
use LogicException;

/** Derive the complete sole-resource deletion set under the current account's confirmation lock.
 * Shared resources stay; unsupported ownership/references refuse before protected intent.
 *
 * @internal
 */
final readonly class ErasureResources
{
    public function __construct(
        private Connection $connection,
        private ErasureResourceQueries $erasureResourceQueries,
        private OwnershipQueries $ownershipQueries,
        private ErasureReferences $erasureReferences,
        private ErasureResourceChecks $checks,
    ) {}

    /** The caller has already reauthenticated and exclusively locked this human account.
     * @return list<OwnershipTarget>
     */
    public function capture(Identity $subject, string $account, bool $mediaCleanup): array
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('erasure.transaction_required');
        }
        $this->erasureResourceQueries->guardSpaces($account);
        $targets = $this->targets($account, (string) $subject);
        $supported = $this->checks->supported($subject, $targets, $mediaCleanup);
        $resources = [];
        $publications = [];
        // Derive actual publication deletions first; their placements cannot retain an original.
        foreach ([false, true] as $media) {
            foreach ($targets as $target) {
                if ($media !== ('media' === $target->kind)) {
                    continue;
                }
                if ($this->deleting(
                    $target,
                    $subject,
                    $supported[$target->kind . ':' . $target->id] ?? false,
                    $publications,
                    $mediaCleanup,
                )) {
                    $resources[$target->kind . ':' . $target->id] = $target;
                    if ('publication' === $target->kind) {
                        $publications[] = $target->id;
                    }
                }
            }
        }
        ksort($resources, SORT_STRING);
        $resources = array_values($resources);
        // Preserve the existing discovery allowance; the separate current-set check still precedes intent.
        $this->checks->selected($subject, $resources);

        return $resources;
    }

    /** @return list<OwnershipTarget> */
    private function targets(string $account, string $uuid): array
    {
        $targets = [];
        foreach ([false, true] as $space) {
            $after = null;
            do {
                $rows = $space ? ($this->erasureResourceQueries)->spacePage($account, $after, 50)
                    : ($this->erasureReferences)->page($account, $uuid, $after, 50);
                foreach (\array_slice($rows, 0, 50) as $row) {
                    $target = new OwnershipTarget(
                        (string) $row['kind'],
                        Identity::fromBytes((string) $row['public_uuid']),
                    );
                    $targets[$target->kind . ':' . $target->id] = $target;
                    $after = new ErasureReferenceCursor($target->kind, $target->id);
                }
            } while (\count($rows) > 50);
        }
        ksort($targets, SORT_STRING);

        return array_values($targets);
    }

    /** @param list<Identity> $publications Actual current publication deletions */
    private function deleting(
        OwnershipTarget $target,
        Identity $subject,
        bool $supported,
        array $publications,
        bool $mediaCleanup,
    ): bool {
        $queries = $this->erasureResourceQueries;
        $owners = $this->ownershipQueries;
        $resource = $queries->resource($target);
        $scope = $owners->scope($target, (string) $resource['id'], false);
        $parent = $this->parent($target, $resource);
        [$direct, $directOthers] = $this->membership($scope, $subject);
        [$space, $spaceOthers] = $this->membership($parent, $subject);
        $owned = $direct || $space;
        $other = $directOthers || $spaceOthers;
        $resolved = $this->resolved($target, $resource, $scope, $parent);
        $shared = $this->shared($target, (string) $resource['id'], $subject);
        $decision = $this->decision($resolved, $owned, $other, $shared, $target->kind);
        if ('media' === $target->kind) {
            $decision = $this->mediaDecision(
                (string) $resource['id'],
                $decision,
                $supported && $resolved && $owned,
                $other,
                $this->retainsPersonalImage($resource, $resolved, $publications, $mediaCleanup),
            );
        }
        if (null === $decision || ($decision && !$supported)) {
            throw new OperationFailed('erasure.resource_reconciliation_required');
        }

        return $decision;
    }

    /** @param array<string,mixed> $resource
     * @return array<string,mixed>|false
     */
    private function parent(OwnershipTarget $target, array $resource): array|false
    {
        if ('publisher' === $target->kind || null === $resource['publisher_id']) {
            return false;
        }

        return $this->ownershipQueries->scope(
            new OwnershipTarget('publisher', $target->id),
            (string) $resource['publisher_id'],
            false,
        );
    }

    /** @param array<string,mixed>|false $scope
     * @return array{bool,bool}
     */
    private function membership(array|false $scope, Identity $subject): array
    {
        // Retain current membership locks even when an unresolved scope cannot authorize deletion.
        $members = $this->erasureResourceQueries->owners(false === $scope ? null : (string) $scope['id']);
        if (false === $scope || '1' !== (string) $scope['resolved']) {
            return [false, false];
        }
        $own = \in_array($subject->bytes(), array_column($members, 'public_uuid'), true);

        return [$own, \count($members) > ($own ? 1 : 0)];
    }

    /** @param array<string,mixed> $resource
     * @param array<string,mixed>|false $scope
     * @param array<string,mixed>|false $parent
     */
    private function resolved(OwnershipTarget $target, array $resource, array|false $scope, array|false $parent): bool
    {
        return false !== $scope && '1' === (string) $scope['resolved']
            && ('publisher' === $target->kind || null === $resource['publisher_id']
                || (false !== $parent
                    && '1' === (string) $parent['resolved']));
    }

    /** Association presence only; never read another participant's marks or preferences. */
    private function shared(OwnershipTarget $target, string $internal, Identity $subject): bool
    {
        $shared = false;
        foreach (($this->erasureResourceQueries)->references($target, $internal) as $reference) {
            if ('run' !== $target->kind || $reference['public_uuid'] !== $subject->bytes()) {
                $shared = true;
            }
        }

        return $shared;
    }

    /** true deletes, false preserves, null requires resolution before any protected intent. */
    private function decision(bool $resolved, bool $owned, bool $other, bool $shared, string $kind): ?bool
    {
        if (!$resolved || ('media' === $kind && $shared)) {
            return null;
        }
        if ($other || ('run' === $kind && $shared)) {
            return false;
        }

        return $owned;
    }

    private function mediaDecision(
        string $internal,
        ?bool $decision,
        bool $selected,
        bool $other,
        bool $retainedUse,
    ): ?bool {
        $media = $this->erasureResourceQueries->media($internal);
        if ('urn:calendify:payload:media-rights:1' !== $media['rights_schema'] || 'ready' !== $media['state']) {
            return null;
        }
        if ($other || $retainedUse) {
            return false;
        }

        // Selected media already proves that all its uses are in the same deletion set.
        return $selected ? true : $decision;
    }

    /** @param array<string,mixed> $resource
     * @param list<Identity> $publications
     */
    private function retainsPersonalImage(
        array $resource,
        bool $resolved,
        array $publications,
        bool $mediaCleanup,
    ): bool {
        return $mediaCleanup && $resolved && null === $resource['publisher_id']
            && $this->erasureResourceQueries->hasSurvivingMediaUse((string) $resource['id'], $publications);
    }
}

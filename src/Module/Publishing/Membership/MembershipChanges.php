<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\CandidateChanges;
use Calendify\Core\Module\Publishing\Persistence\MembershipQueries;
use Calendify\Core\Module\Publishing\PublicationChangeMaintenance;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Shared\Log\OperationLog;
use Psr\Clock\ClockInterface;

/** Coordinates membership changes, classification invalidation and audit after authority locks.
 * @internal
 */
final readonly class MembershipChanges
{
    public function __construct(
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private MembershipQueries $membershipQueries,
        private CandidateChanges $candidateChangeCapture,
        private PublicationChangeMaintenance $classificationMaintenance,
        private CollectionPeriods $collectionPeriods,
    ) {}

    public function placement(Identity $collection, Identity $placement, bool $current = false): ?Identity
    {
        return $this->membershipQueries->placementChild($collection, $placement, $current);
    }

    /**
     * @param array<string, mixed> $parent
     * @param array<string, mixed> $child
     */
    public function insert(Identity $id, MembershipDraft $draft, array $parent, array $child): void
    {
        $this->candidateChangeCapture->membership((string) $parent['id'], (string) $child['id']);
        $this->membershipQueries->insertMembership($id, $draft, $parent, $child);
        (new CompositionGraph(membershipQueries: $this->membershipQueries))->check(
            (string) $parent['id'],
            'content' === $child['kind'],
        );
        $this->classificationMaintenance->invalidate([(string) $parent['id']], candidateChanges: false);
        $this->collectionPeriods->changed([(string) $parent['id']]);
    }

    /** @return array<string, mixed>|false */
    public function current(string $parent, Identity $placement): array|false
    {
        return $this->membershipQueries->placementFields($parent, $placement);
    }

    public function remove(string $parent, Identity $placement): void
    {
        $this->capture($parent, $placement);
        $this->membershipQueries->removeMembership($parent, $placement);
        $this->classificationMaintenance->invalidate([$parent], candidateChanges: false);
        $this->collectionPeriods->changed([$parent]);
    }

    private function capture(string $parent, Identity $placement): void
    {
        $child = $this->membershipQueries->placementChildKey($parent, $placement);
        if (false !== $child) {
            $this->candidateChangeCapture->membership($parent, (string) $child);
        }
    }

    public function revise(string $parent, Identity $placement, MembershipDraft $draft): void
    {
        $this->capture($parent, $placement);
        $this->membershipQueries->reviseMembership($draft, $parent, $placement);
        $this->classificationMaintenance->invalidate([$parent], candidateChanges: false);
        $this->collectionPeriods->changed([$parent]);
    }

    /** @param array<string, mixed> $parent */
    public function finish(
        array $parent,
        AccountAuthority $account,
        Identity $placement,
        string $action,
    ): MembershipChangeResult {
        $now = $this->clock->now();
        $this->membershipQueries->advanceMembershipVersion($now, $parent);
        $version = (string) $this->membershipQueries->membershipVersion($parent);
        $this->operationLog->record(
            $action,
            'success',
            $now,
            $account,
            Identity::fromBytes((string) $parent['public_uuid']),
            resourceVersion: $version,
        );

        return new MembershipChangeResult($placement, $version);
    }
}

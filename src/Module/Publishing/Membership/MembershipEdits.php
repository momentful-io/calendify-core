<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\MainCollectionWorkflow;

/** Mutations do not reserve capacity or allocate a new logical placement.
 * @internal
 */
final readonly class MembershipEdits
{
    public function __construct(
        private MembershipChanges $membershipChanges,
        private MembershipAccess $membershipAccess,
        private MainCollectionWorkflow $mainCollectionWorkflow,
        private MembershipPolicy $membershipPolicy,
    ) {}

    public function remove(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $version,
        ?string $contentVersion,
    ): MembershipChangeResult {
        $existing = $this->membershipChanges->placement($collection, $placement);
        [$account, $parent, $child] = $this->membershipAccess->lock($actor, $collection, $existing);
        if (null === $existing || null === $this->membershipChanges->placement($collection, $placement, true)) {
            return new MembershipChangeResult($placement, (string) $parent['version']);
        }
        $this->membershipAccess->requireVersion($parent, $version);
        $newChildVersion = $this->mainCollectionWorkflow->clearRemovedMembership(
            $account,
            $parent,
            $child ?? throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            ),
            $placement,
            $contentVersion,
        );
        $this->membershipChanges->remove((string) $parent['id'], $placement);
        $result = $this->membershipChanges->finish($parent, $account, $placement, 'membership.remove');

        return new MembershipChangeResult($result->id, $result->collectionVersion, $newChildVersion);
    }

    public function reposition(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $version,
        int $position,
    ): MembershipChangeResult {
        [$account, $parent, $child, $row] = $this->context($actor, $collection, $placement, $version);
        $draft = new MembershipDraft(
            $collection,
            Identity::fromBytes((string) $child['public_uuid']),
            $position,
            null === $row['offset_days'] ? null : (int) $row['offset_days'],
            null === $row['offset_seconds'] ? null : (int) $row['offset_seconds'],
        );
        $this->membershipPolicy->validate($actor->id, $draft, $parent, $child);
        $this->membershipChanges->revise((string) $parent['id'], $placement, $draft);

        return $this->membershipChanges->finish($parent, $account, $placement, 'membership.reposition');
    }

    /** @return array{AccountAuthority, array<string, mixed>, array<string, mixed>, array<string, mixed>} */
    private function context(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $version,
    ): array {
        $uuid = $this->membershipChanges->placement($collection, $placement) ?? throw new OperationFailed(
            'resource.not_found', failureKind: FailureKind::NotFound, failureCode: 'resource.not_found',
        );
        [$account, $parent, $child] = $this->membershipAccess->lock($actor, $collection, $uuid);
        $row = $this->membershipChanges->current((string) $parent['id'], $placement);
        if (false === $row || null === $child) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $this->membershipAccess->requireVersion($parent, $version);

        return [$account, $parent, $child, $row];
    }

    public function revise(
        AuthenticatedAccount $actor,
        Identity $placement,
        MembershipDraft $draft,
        string $version,
    ): MembershipChangeResult {
        [$account, $parent, $child] = $this->context($actor, $draft->collection, $placement, $version);
        if ($draft->child->bytes() !== $child['public_uuid']) {
            throw new OperationFailed('membership.identity_conflict');
        }
        $this->membershipPolicy->validate($actor->id, $draft, $parent, $child);
        $this->membershipChanges->revise((string) $parent['id'], $placement, $draft);

        return $this->membershipChanges->finish($parent, $account, $placement, 'membership.revise');
    }
}

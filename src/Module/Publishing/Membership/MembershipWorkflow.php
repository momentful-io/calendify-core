<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Doctrine\DBAL\Connection;
use LogicException;

/** Ordinary admission and already-locked composition share one policy, capacity and audit write path.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class MembershipWorkflow
{
    public function __construct(
        private Connection $connection,
        private MembershipAccess $membershipAccess,
        private MembershipPolicy $membershipPolicy,
        private MembershipChanges $membershipChanges,
    ) {}

    public function attach(
        AuthenticatedAccount $actor,
        Identity $request,
        MembershipDraft $draft,
        string $version,
        int $maxMembers,
    ): MembershipChangeResult {
        [$account, $rows] = $this->membershipAccess->resources($actor, [$draft->collection, $draft->child]);

        return $this->attachLocked(
            $actor->id,
            $account,
            $rows[(string) $draft->collection],
            $rows[(string) $draft->child],
            $request,
            $draft,
            $version,
            $maxMembers,
        );
    }

    /** Reuse the owning write's current locked metadata, retaining ordinary policy/capacity/audit effects.
     * @param array<string,mixed> $parent
     * @param array<string,mixed> $child
     */
    public function attachLocked(
        Identity $actor,
        AccountAuthority $account,
        array $parent,
        array $child,
        Identity $request,
        MembershipDraft $draft,
        string $version,
        int $maxMembers,
    ): MembershipChangeResult {
        if (!$this->connection->isTransactionActive() || $parent['public_uuid'] !== $draft->collection->bytes()
            || $child['public_uuid'] !== $draft->child->bytes()) {
            throw new LogicException('write.locked_membership_required');
        }
        $access = $this->membershipAccess;
        $access->requirePair($parent, $child, $account);
        $access->requireVersion($parent, $version);
        $policy = $this->membershipPolicy;
        $policy->validate($actor, $draft, $parent, $child);
        $changes = $this->membershipChanges;
        $existing = $changes->placement($draft->collection, $request, true);
        if (null !== $existing) {
            $fields = $changes->current((string) $parent['id'], $request);
            $this->requireSamePlacement($existing, $draft, $fields);

            return new MembershipChangeResult($request, (string) $parent['version']);
        }
        $policy->capacity($parent, $child, $maxMembers);
        $id = $request;
        $changes->insert($id, $draft, $parent, $child);
        $result = $changes->finish($parent, $account, $id, 'membership.attach');

        return $result;
    }

    /** Require the extant client UUID to identify this exact placement.
     * @param array<string,mixed>|false $fields
     */
    private function requireSamePlacement(Identity $existing, MembershipDraft $draft, array|false $fields): void
    {
        if ($existing->bytes() !== $draft->child->bytes() || false === $fields
            || (int) $fields['position'] !== $draft->position
            || (null === $fields['offset_days'] ? null : (int) $fields['offset_days']) !== $draft->offsetDays
            || (null === $fields['offset_seconds'] ? null : (int) $fields['offset_seconds'])
            !== $draft->offsetSeconds) {
            throw new OperationFailed('membership.identity_conflict');
        }
    }
}

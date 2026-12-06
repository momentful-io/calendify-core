<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Ownership;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOfferPage;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRolePage;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipState;
use Calendify\Core\Api\IdentityAccess\OwnershipInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;

/** Public facade over cohesive proposal and acceptance workflows.
 * Concrete input/output DTOs and the three cohesive workflows define the public boundary;
 * replacing them with untyped data or per-method facades would weaken it.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Ownership implements OwnershipInterface
{
    public function __construct(
        private OwnershipProposals $proposals,
        private OwnershipAcceptance $acceptance,
        private OwnershipRoles $roleChoices,
    ) {}

    public function roles(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        ?Identity $after = null,
        int $limit = 25,
    ): OwnershipRolePage {
        return $this->roleChoices->page($actor, $target, $after, $limit);
    }

    public function state(AuthenticatedAccount $actor, OwnershipTarget $target): OwnershipState
    {
        return $this->proposals->state($actor, $target);
    }

    public function reconcile(
        AuthenticatedAccount $operator,
        OwnershipTarget $target,
        string $resourceVersion,
        Identity $recipient,
        ?OwnershipRole $role = null,
    ): OwnershipOffer {
        return $this->proposals->propose($operator, $target, '0', $resourceVersion, $recipient, 'reconcile', $role);
    }

    public function propose(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
        Identity $recipient,
        string $mode = 'coown',
        ?OwnershipRole $role = null,
    ): OwnershipOffer {
        if (!\in_array($mode, ['coown', 'transfer'], true)) {
            throw new InvalidInput('ownership.invalid_offer');
        }

        return $this->proposals->propose(
            $actor,
            $target,
            $ownershipVersion,
            $resourceVersion,
            $recipient,
            $mode,
            $role,
        );
    }

    public function offers(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 25): OwnershipOfferPage
    {
        return $this->proposals->offers($actor, $after, $limit);
    }

    public function offer(AuthenticatedAccount $actor, Identity $offer): OwnershipOffer
    {
        return $this->proposals->offer($actor, $offer);
    }

    public function accept(AuthenticatedAccount $actor, Identity $offer, string $expectedVersion): OwnershipOffer
    {
        return $this->acceptance->accept($actor, $offer, $expectedVersion);
    }

    public function close(
        AuthenticatedAccount $actor,
        Identity $offer,
        string $expectedVersion,
        string $decision,
    ): OwnershipOffer {
        return $this->proposals->close($actor, $offer, $expectedVersion, $decision);
    }

    public function leave(
        AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
    ): OwnershipState {
        return $this->proposals->leave($actor, $target, $ownershipVersion, $resourceVersion);
    }
}

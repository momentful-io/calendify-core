<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOffer;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOfferPage;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRolePage;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipState;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;

/** Inspect current ownership and manage explicit ownership roles and transfer offers under Core authority. */
interface OwnershipInterface
{
    public function state(Value\Authority\AuthenticatedAccount $actor, OwnershipTarget $target): OwnershipState;

    public function roles(
        Value\Authority\AuthenticatedAccount $actor,
        OwnershipTarget $target,
        ?Identity $after = null,
        int $limit = 25,
    ): OwnershipRolePage;

    public function propose(
        Value\Authority\AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
        Identity $recipient,
        string $mode = 'coown',
        ?OwnershipRole $role = null,
    ): OwnershipOffer;

    /** Explicit operator reconciliation only for unresolved ownership, with named recipient consent. */
    public function reconcile(
        Value\Authority\AuthenticatedAccount $operator,
        OwnershipTarget $target,
        string $resourceVersion,
        Identity $recipient,
        ?OwnershipRole $role = null,
    ): OwnershipOffer;

    public function offers(
        Value\Authority\AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
    ): OwnershipOfferPage;

    public function offer(Value\Authority\AuthenticatedAccount $actor, Identity $offer): OwnershipOffer;

    public function accept(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $offer,
        string $expectedVersion,
    ): OwnershipOffer;

    public function close(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $offer,
        string $expectedVersion,
        string $decision,
    ): OwnershipOffer;

    /** Last owners must transfer or explicitly delete; leaving preserves remaining genuine ownership. */
    public function leave(
        Value\Authority\AuthenticatedAccount $actor,
        OwnershipTarget $target,
        string $ownershipVersion,
        string $resourceVersion,
    ): OwnershipState;
}

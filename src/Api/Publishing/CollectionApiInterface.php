<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface CollectionApiInterface extends AuthoredPublicationsInterface
{
    /** Atomically apply the selected fields after current permission and revision checks. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Dto\CollectionPatch $patch,
    ): PublicationRevision;

    /** @phpstan-impure Current database admission and data can change between calls. */
    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?Dto\Collection;

    /** Readable direct entries with placement identities; no management grant or temporal expansion required. */
    public function entries(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): Dto\MembershipPage;

    /** Current management authority plus independent read admission; no date window or hidden-member total. */
    public function members(
        AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): Dto\MembershipPage;

    /** Client placement UUID; an identical retry at the current aggregate revision preserves its identity. */
    public function attach(
        AuthenticatedAccount $actor,
        Identity $request,
        MembershipDraft $draft,
        string $expectedVersion,
    ): MembershipChangeResult;

    public function remove(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $expectedVersion,
        ?string $contentVersion = null,
    ): MembershipChangeResult;

    public function reposition(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $expectedVersion,
        int $position,
    ): MembershipChangeResult;

    public function revise(
        AuthenticatedAccount $actor,
        Identity $placement,
        MembershipDraft $draft,
        string $expectedVersion,
    ): MembershipChangeResult;

    /** Associate/update one reusable publisher location, or remove only that association. */
    public function setRoom(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Identity $location,
        ?string $liveStreamUrl = null,
        bool $remove = false,
    ): PublicationRevision;
}

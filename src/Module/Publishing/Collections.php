<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\Dto\Collection;
use Calendify\Core\Api\Publishing\Dto\CollectionPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipChangeResult;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Dto\MembershipPage;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\Publications;

/** Collection facade over authored lifecycle, placement and main-collection operations.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Collections extends AuthoredPublications implements CollectionApiInterface
{
    public function __construct(
        Publications $publications,
        PublicationEdits $edits,
        PublicationDeletion $deletion,
        private Membership\Memberships $members,
        ?CatalogueReaderInterface $catalogue = null,
    ) {
        parent::__construct($publications, $edits, $deletion, $catalogue);
    }

    /** Apply this resource's typed fields through the common guarded Core operation. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        CollectionPatch $patch,
    ): PublicationRevision {
        return $this->edits->update($actor, $id, $expectedVersion, $patch);
    }

    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?Collection
    {
        $view = $this->publications->get($actor, $id, $locale);

        return $view instanceof Collection ? $view : null;
    }

    public function entries(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): MembershipPage {
        return $this->members->entries($actor, $collection, $locale, $after, $limit);
    }

    public function members(
        AuthenticatedAccount $actor,
        Identity $collection,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): MembershipPage {
        return $this->members->members($actor, $collection, $locale, $after, $limit);
    }

    /** Client-supplied actor-scoped placement UUID; an identical retry requires the current parent revision and acknowledges that revision. */
    public function attach(
        AuthenticatedAccount $actor,
        Identity $request,
        MembershipDraft $draft,
        string $expectedVersion,
    ): MembershipChangeResult {
        return $this->members->attach($actor, $request, $draft, $expectedVersion);
    }

    public function remove(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $expectedVersion,
        ?string $contentVersion = null,
    ): MembershipChangeResult {
        return $this->members->remove($actor, $collection, $placement, $expectedVersion, $contentVersion);
    }

    public function reposition(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        string $expectedVersion,
        int $position,
    ): MembershipChangeResult {
        return $this->members->reposition($actor, $collection, $placement, $expectedVersion, $position);
    }

    public function revise(
        AuthenticatedAccount $actor,
        Identity $placement,
        MembershipDraft $draft,
        string $expectedVersion,
    ): MembershipChangeResult {
        return $this->members->revise($actor, $placement, $draft, $expectedVersion);
    }

    protected function kind(): string
    {
        return 'collection';
    }
}

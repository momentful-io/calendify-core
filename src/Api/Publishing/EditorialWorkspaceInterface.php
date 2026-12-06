<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Dto\PublisherEditingContext;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\EditorialPage;
use Calendify\Core\Api\Publishing\Dto\PublicationEditingContext;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface EditorialWorkspaceInterface
{
    /** @return EditorialPage<PublisherEditingContext> */
    public function publishers(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 30): EditorialPage;

    public function publisher(AuthenticatedAccount $actor, Identity $id): PublisherEditingContext;

    /** Current Core authorization for the explicit publisher-creation form request. */
    public function publisherCreation(AuthenticatedAccount $actor): void;

    /** Explicit creation request, rather than treating a capability-list omission as a denial. */
    public function creation(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $type,
        ?Identity $context = null,
    ): PublisherEditingContext;

    /** @return EditorialPage<PublicationEditingContext> */
    public function publications(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
        ?string $type = null,
    ): EditorialPage;

    public function item(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): PublicationEditingContext;

    /** Optional current editing capabilities for navigation; absence is not a denied command. */
    public function editableItem(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
    ): ?PublicationEditingContext;

    /** Current category-field preflight with audited denials; reuse/private-read remain independent. */
    public function categoryItem(
        AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
    ): PublicationEditingContext;

    /** Management permits version/clear, while current selection/choices require independent read. */
    public function mainCollectionChoices(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 30,
    ): Dto\MainCollectionChoices;
}

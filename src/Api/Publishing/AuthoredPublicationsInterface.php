<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationDto;
use Calendify\Core\Api\Publishing\Dto\DeletionPreview;
use Calendify\Core\Api\Publishing\Dto\DeletionResult;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;

/** Shared authored fields and lifecycle. Consume through entries or collections, never as another resource family. */
interface AuthoredPublicationsInterface
{
    /** Shared catalogue filters, capped current-authorized total metadata and continuation, restricted to this family.
     * Requires the existing configured catalogue reader; a different query kind cannot widen the result.
     *
     * @phpstan-impure
     */
    public function list(?AuthenticatedAccount $actor, Dto\CatalogueQuery $query): Dto\CataloguePage;

    public function create(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        ?Identity $id = null,
    ): PublicationRevision;

    /** Current authority/data are queried again per call; denial may write a safe audit.
     * @phpstan-impure
     */
    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?PublicationDto;

    /** Resolve an existing publisher-scoped authored slug under ordinary item-local rights. */
    public function resolve(?AuthenticatedAccount $actor, Identity $publisher, string $slug): ?Dto\PublicationReference;

    /** Independently admitted canonical context, optional main collection and current associated links.
     * @phpstan-impure
     */
    public function context(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): Dto\PublicationContext;

    /** Current context collections of an admitted content or admitted contents within a collection.
     * @phpstan-impure
     */
    public function contextCollections(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): Dto\ContextCollectionPage;

    /** Authorized edit metadata only; this operation never hydrates private text or payloads. */
    public function currentVersion(
        AuthenticatedAccount $actor,
        Identity $id,
        bool $collectionRequired = false,
    ): PublicationRevision;

    public function planDeletion(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): DeletionPreview;

    /** Delete the target at its current aggregate revision; Core owns dependent consistency checks. */
    public function deleteOne(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): DeletionResult;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\AuthoredPublicationsInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationView;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\ContextCollectionPage;
use Calendify\Core\Api\Publishing\Dto\DeletionPreview;
use Calendify\Core\Api\Publishing\Dto\DeletionResult;
use Calendify\Core\Api\Publishing\Dto\PublicationContext;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Publishing\Dto\PublicationReference;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\Publications;

/**
 * The typed public facade shares reads, edits, deletion and an optional configured catalogue. Public identity/text/time/detail
 * and deletion DTOs are required contract types, not additional service collaborators.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
abstract readonly class AuthoredPublications implements AuthoredPublicationsInterface
{
    public function __construct(
        protected Publications $publications,
        protected PublicationEdits $edits,
        protected PublicationDeletion $deletion,
        protected ?CatalogueReaderInterface $catalogue = null,
    ) {}

    public function list(?AuthenticatedAccount $actor, CatalogueQuery $query): CataloguePage
    {
        return ($this->catalogue ?? throw new OperationFailed(
            'capability.unavailable',
            failureKind: FailureKind::Unavailable,
            failureCode: 'capability.unavailable',
        ))->read($actor, $query->forKind($this->kind()));
    }

    abstract protected function kind(): string;

    public function create(
        AuthenticatedAccount $actor,
        PublicationDraft $draft,
        ?Identity $id = null,
    ): PublicationRevision {
        return $this->publications->create($actor, $draft, $id);
    }

    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?PublicationView
    {
        return $this->publications->get($actor, $id, $locale);
    }

    public function resolve(?AuthenticatedAccount $actor, Identity $publisher, string $slug): ?PublicationReference
    {
        return $this->publications->resolve($actor, $publisher, $slug);
    }

    public function context(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): PublicationContext {
        return $this->publications->context($actor, $id, $locale, $after, $limit);
    }

    public function contextCollections(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $locale = 'en',
        ?Identity $after = null,
        int $limit = 20,
    ): ContextCollectionPage {
        return $this->publications->contextCollections($actor, $id, $locale, $after, $limit);
    }

    /** Authorized edit metadata only; this operation never hydrates private text or payloads. */
    public function currentVersion(
        AuthenticatedAccount $actor,
        Identity $id,
        bool $collectionRequired = false,
    ): PublicationRevision {
        return $this->edits->currentVersion($actor, $id, $collectionRequired);
    }

    public function setRoom(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Identity $location,
        ?string $liveStreamUrl = null,
        bool $remove = false,
    ): PublicationRevision {
        return $this->edits->setRoom($actor, $id, $expectedVersion, $location, $liveStreamUrl, $remove);
    }

    public function planDeletion(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): DeletionPreview
    {
        return $this->deletion->plan($actor, $id, $locale);
    }

    public function deleteOne(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): DeletionResult
    {
        return $this->deletion->deleteOne($actor, $id, $expectedVersion);
    }
}

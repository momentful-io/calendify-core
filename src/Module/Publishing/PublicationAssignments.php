<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;

/** Shared optional authored assignments, retaining the caller's current locked authority. @internal */
final readonly class PublicationAssignments
{
    public function __construct(
        private PublicationLocations $publicationLocations,
        private Persistence\LocationQueries $locationQueries,
        private PublicationPeople $publicationPeople,
        private PublicationCategories $publicationCategories,
    ) {}

    /** Shared optional-field assignments for ordinary creation and source-owned definitions. */
    public function apply(
        string $internal,
        string $publisher,
        PublicationDraft $draft,
        TypeDefinition $type,
        AccountAuthority $account,
        bool $creating = false,
    ): void {
        if (null !== $draft->location || null !== $draft->locationId) {
            $location = $this->publicationLocations->resolve(
                $account,
                $publisher,
                $type,
                $draft->location,
                $draft->locationId,
                $internal,
            );
            $this->locationQueries->attach($internal, $location);
        }
        if (null !== $draft->people) {
            $this->publicationPeople->replace($account, $publisher, $type, $internal, $draft->people, $creating);
        }
        if (null !== $draft->categories) {
            $this->publicationCategories->replace($account, $publisher, $type, $internal, $draft->categories);
        }
    }
}

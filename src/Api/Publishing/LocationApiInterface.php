<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\Location;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;

/** Read and edit publisher-owned locations with current authority and aggregate revision checks. */
interface LocationApiInterface
{
    /** An optional client identity supports create recovery; an existing identity always conflicts. */
    public function create(
        AuthenticatedAccount $actor,
        Identity $publisher,
        LocationDetails $details,
        ?Identity $identity = null,
    ): Location;

    /** Atomic1..500 creations, keyed by caller UUID; existing identities always conflict.
     * @param array<array-key,mixed> $locations UUID => LocationDetails
     *
     * @return list<Location> Input order
     */
    public function createMany(AuthenticatedAccount $actor, Identity $publisher, array $locations): array;

    public function catalogue(
        AuthenticatedAccount $actor,
        Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): Dto\LocationPage;

    /** Current manage/field/use preflight; rooms explicitly selects the collection room field. */
    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        ?Identity $after = null,
        int $limit = 25,
        bool $rooms = false,
        ?string $resource = null,
    ): Dto\LocationPage;

    /** Current manage authority and unused reference preflight for the native editor. */
    public function editing(AuthenticatedAccount $actor, Identity $id): Location;

    /** @phpstan-impure */
    public function get(AuthenticatedAccount $actor, Identity $id): Location;

    /** Replace complete authored details after current permission and revision checks. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        LocationDetails $patch,
    ): Location;

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void;
}

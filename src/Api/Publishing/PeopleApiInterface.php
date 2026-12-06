<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\Person;
use Calendify\Core\Api\Publishing\Dto\PersonPage;
use Calendify\Core\Api\Publishing\Dto\PersonProfile;
use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;

/** Explicit publisher catalogue operations; these do not confer publication/private-account access. */
interface PeopleApiInterface
{
    /** An optional client identity supports create recovery; an existing identity always conflicts. */
    public function create(
        AuthenticatedAccount $actor,
        Identity $publisher,
        PersonDetails $details,
        ?Identity $identity = null,
    ): Person;

    /** Atomic1..500 creations, keyed by caller UUID; existing identities always conflict.
     * @param array<array-key,mixed> $people UUID => PersonDetails
     *
     * @return list<Person> Input order
     */
    public function createMany(AuthenticatedAccount $actor, Identity $publisher, array $people): array;

    public function catalogue(
        AuthenticatedAccount $actor,
        Identity $publisher,
        ?Identity $after = null,
        int $limit = 25,
    ): PersonPage;

    /** Publisher choices derived from current content manage/field/use authority; no private publication preview. */
    public function forPublication(
        AuthenticatedAccount $actor,
        Identity $publication,
        ?Identity $after = null,
        int $limit = 25,
        ?string $resource = null,
    ): PersonPage;

    /** @phpstan-impure */
    public function get(AuthenticatedAccount $actor, Identity $id): Person;

    /** Name/biography and related entries admitted by current publication read authority.
     * Unused/private-only persons are indistinguishable from missing ones. Publisher/account data
     * and management rights are not exposed. UUID keyset pages remain current on every call.
     */
    public function profile(
        ?AuthenticatedAccount $actor,
        Identity $id,
        ?Identity $after = null,
        int $limit = 25,
        string $locale = 'en',
    ): PersonProfile;

    /** Current manage/reference preflight for a form, without widening read authority. */
    public function editing(AuthenticatedAccount $actor, Identity $id): Person;

    /** Replace complete authored details after current permission and revision checks. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        PersonDetails $patch,
    ): Person;

    public function delete(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): void;
}

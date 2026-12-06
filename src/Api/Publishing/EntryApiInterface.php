<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;

/** Events, sessions and installed individual content types. Collection UUIDs never resolve here. */
interface EntryApiInterface extends AuthoredPublicationsInterface
{
    /** Atomically apply the selected fields after current permission and revision checks. */
    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        Dto\EntryPatch $patch,
    ): PublicationRevision;

    /** @phpstan-impure Current database admission and data can change between calls. */
    public function get(?AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): ?Dto\Entry;

    /** Follow-up/substitute cards, or incoming predecessors, with independent current read admission.
     * @phpstan-impure
     */
    public function related(
        ?AuthenticatedAccount $actor,
        Identity $id,
        string $relation,
        bool $incoming = false,
        string $locale = 'en',
        ?string $cursor = null,
        int $limit = 20,
    ): Dto\CataloguePage;

    /** Event relation candidates; requires source management, field rights and genuine ownership.
     * @phpstan-impure
     */
    public function relationChoices(
        AuthenticatedAccount $actor,
        Identity $source,
        Dto\CatalogueQuery $query,
    ): Dto\EventRelationChoices;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\CataloguePage;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;

/** Search currently readable publication and publisher identities without expanding occurrence pages. */
interface CatalogueReaderInterface
{
    /** Known-ID lookup without directory admission. Input order is preserved; unavailable IDs are omitted opaquely.
     * @param list<Identity> $ids At most 500, duplicate identities are returned once
     *
     * @return list<Dto\PublicationPreview>
     *
     * @phpstan-impure
     */
    public function previews(?AuthenticatedAccount $actor, array $ids, string $locale = 'en'): array;

    /** One authorized display view; native matches span effective translations independently of display language before ranking/count/page.
     * @phpstan-impure
     */
    public function read(?AuthenticatedAccount $actor, CatalogueQuery $query): CataloguePage;

    /** Exact current-readable relation scope, chronological shared paging without directory admission.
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
    ): CataloguePage;

    /** Current readable owned/shared-main event choices; time is validated against the final object at save.
     * @phpstan-impure
     */
    public function relationChoices(
        AuthenticatedAccount $actor,
        Identity $source,
        CatalogueQuery $query,
    ): Dto\EventRelationChoices;

    /** Complete matching identity scope, then deduplicated absolute appointment paging in a finite window.
     * Publishers/undated identities and unanchored relative entries have no global calendar dates.
     *
     * @phpstan-impure
     */
    public function occurrences(
        ?AuthenticatedAccount $actor,
        CatalogueQuery $selection,
        OccurrenceQuery $window,
    ): Dto\CatalogueOccurrencePage;
}

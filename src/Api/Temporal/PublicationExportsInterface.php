<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Export\FormattedPublication;

/** Complete authorized values share one consistent view. Text filters use native title prefixes
 * across effective translations independently of display locale, including explicit occurrence titles.
 * Derived-title recovery runs in a separate freshly authorized write before a new read attempt.
 */
interface PublicationExportsInterface
{
    /** One currently owned live start, using its unchanged anchor and current programme definitions. */
    public function exportProgrammeRun(
        AuthenticatedAccount $actor,
        Identity $run,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication;

    /** Current owner's favorite-session agenda; follows and non-session bookmarks cannot widen it. */
    public function exportFavoriteSessions(
        AuthenticatedAccount $actor,
        OccurrenceQuery $query,
        string $format,
        ?Identity $context = null,
    ): FormattedPublication;

    /** Same complete finite output for standalone content or sessions; no collection is inferred. */
    public function exportEntry(
        ?AuthenticatedAccount $actor,
        Identity $entry,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication;

    /** Complete finite collection output, independent of calendar page size/continuations. */
    public function exportCollection(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceQuery $query,
        string $format,
    ): FormattedPublication;
}

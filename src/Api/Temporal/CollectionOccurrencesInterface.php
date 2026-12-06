<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\CollectionOccurrencePage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface CollectionOccurrencesInterface
{
    /** Return a complete authorized page for adapter serialization and delivery. */
    public function read(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        OccurrenceQuery $query,
    ): CollectionOccurrencePage;

    /** Completed fixed occurrences across authored history; unsupported providers fail explicitly. */
    public function history(
        ?AuthenticatedAccount $actor,
        Identity $collection,
        Dto\OccurrenceHistoryQuery $query,
    ): Dto\CollectionHistoryPage;
}

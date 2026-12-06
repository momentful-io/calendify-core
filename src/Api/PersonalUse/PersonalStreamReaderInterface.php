<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Dto\PersonalStreamPage;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface PersonalStreamReaderInterface
{
    public function read(AuthenticatedAccount $actor, OccurrenceQuery $query): PersonalStreamPage;

    /** Own favorite session occurrences, independent of calendar follows or programme starts. */
    public function favoriteSessions(AuthenticatedAccount $actor, OccurrenceQuery $query): PersonalStreamPage;
}

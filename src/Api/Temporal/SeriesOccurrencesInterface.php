<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface SeriesOccurrencesInterface
{
    /** @return list<TemporalOccurrence> Complete unit output in the requested window, without editorial display fields */
    public function read(?AuthenticatedAccount $actor, Identity $content, Identity $series, ReadWindow $window): array;
}

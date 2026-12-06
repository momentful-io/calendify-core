<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;

/** Authorized exhaustive relative-run time results; no internal transaction callback is exposed. */
interface RunOccurrencesInterface
{
    /** @return list<TemporalOccurrence> */
    public function read(AuthenticatedAccount $actor, ReadWindow $window): array;
}

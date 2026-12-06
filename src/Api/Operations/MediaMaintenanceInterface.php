<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;

/** Administrator maintenance for previously authorized pending media deletions. */
interface MediaMaintenanceInterface
{
    public function purgeDeletions(AuthenticatedAccount $actor, int $limit = 100): int;
}

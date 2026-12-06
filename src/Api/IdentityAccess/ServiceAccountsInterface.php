<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface ServiceAccountsInterface
{
    public function create(Value\Authority\AuthenticatedAccount $operator, string $username): Identity;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use SensitiveParameter;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface ApiAuthenticationInterface
{
    public function authenticate(
        #[SensitiveParameter]
        string $wire,
    ): AuthenticatedAccount;
}

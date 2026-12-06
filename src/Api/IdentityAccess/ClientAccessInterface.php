<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use SensitiveParameter;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface ClientAccessInterface
{
    public function exchange(
        #[SensitiveParameter]
        string $credential,
        Value\Network\ClientAddress $address,
    ): Value\Credential\AccessToken;

    public function authenticate(
        #[SensitiveParameter]
        string $token,
    ): Value\Authority\AuthenticatedAccount;
}

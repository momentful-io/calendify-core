<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use SensitiveParameter;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface NativeSessionsInterface
{
    public function password(
        #[SensitiveParameter]
        string $identifier,
        #[SensitiveParameter]
        string $password,
        Value\Network\ClientAddress $address,
    ): SessionAuthentication;

    public function refresh(
        #[SensitiveParameter]
        string $wire,
        Value\Network\ClientAddress $address,
    ): SessionAuthentication;

    public function logout(Value\Authority\AuthenticatedAccount $actor): void;
}

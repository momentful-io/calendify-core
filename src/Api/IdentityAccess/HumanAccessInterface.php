<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ApiSession;
use SensitiveParameter;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface HumanAccessInterface
{
    public function password(
        #[SensitiveParameter]
        string $identifier,
        #[SensitiveParameter]
        string $password,
        Value\Network\ClientAddress $address,
    ): ApiSession;

    public function refresh(
        #[SensitiveParameter]
        string $wire,
        Value\Network\ClientAddress $address,
    ): ApiSession;

    public function logout(Value\Authority\AuthenticatedAccount $actor): void;

    public function logoutEverywhere(Value\Authority\AuthenticatedAccount $actor): void;
}

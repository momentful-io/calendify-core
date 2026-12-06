<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ManagedAccount;
use Calendify\Core\Api\IdentityAccess\Dto\ManagedAccountPage;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Operator account-state operations; every invocation rechecks current administrative authority. */
interface AccountAdministrationInterface
{
    public function accounts(
        Value\Authority\AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
    ): ManagedAccountPage;

    public function account(Value\Authority\AuthenticatedAccount $actor, Identity $id): ManagedAccount;

    public function state(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        bool $enabled,
        #[SensitiveParameter] string $reason,
    ): ManagedAccount;
}

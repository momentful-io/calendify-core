<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;
use Calendify\Core\Api\Value\Identity;

/** Read and update installed role/action definitions with current role-management authority. */
interface RoleDefinitionsInterface
{
    public function get(Value\Authority\AuthenticatedAccount $actor, Identity $id): RoleDefinition;

    /** @return array{items:list<RoleDefinition>,next:?Identity} */
    public function page(Value\Authority\AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 25): array;
}

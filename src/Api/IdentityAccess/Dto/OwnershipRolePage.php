<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current ownership-role operation results and their bounded continuation. */
final readonly class OwnershipRolePage
{
    /** @param list<RoleDefinition> $items Current roles held in the target scope, never global administrative catalogue access. */
    public function __construct(public array $items, public ?Identity $next) {}
}

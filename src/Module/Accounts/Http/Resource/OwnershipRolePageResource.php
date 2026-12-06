<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRolePage;
use Calendify\Core\Api\IdentityAccess\Dto\RoleDefinition;

final readonly class OwnershipRolePageResource
{
    /** @param list<array{id:string,version:string,label:string,permissions:list<string>}> $items */
    public function __construct(public array $items, public ?string $next) {}

    public static function from(OwnershipRolePage $page): self
    {
        return new self(
            array_map(
                static fn(RoleDefinition $role): array => [
                    'id' => (string) $role->id,
                    'version' => $role->version,
                    'label' => $role->label,
                    'permissions' => $role->permissions,
                ],
                $page->items,
            ), null === $page->next ? null : (string) $page->next,
        );
    }
}

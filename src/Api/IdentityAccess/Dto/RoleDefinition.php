<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Role-definition operation input/result describing installed actions and scope, without granting itself. */
final readonly class RoleDefinition
{
    /** @param list<string> $permissions */
    public function __construct(
        public Identity $id,
        public string $key,
        public string $label,
        public string $version,
        public array $permissions,
    ) {}
}

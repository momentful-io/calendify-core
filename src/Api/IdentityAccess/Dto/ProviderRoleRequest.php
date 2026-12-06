<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Private application state, delivered only to its owner or a current roles manager. */
final readonly class ProviderRoleRequest
{
    public function __construct(
        public Identity $id,
        public Identity $account,
        public string $state,
        public string $reason,
        public string $createdAt,
        public ?string $reviewedAt,
    ) {}
}

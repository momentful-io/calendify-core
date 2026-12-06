<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;

/** Current ownership-operation result and revision; transported roles are not a substitute for a fresh Core check. */
final readonly class OwnershipState
{
    /** @param list<Identity> $owners */
    public function __construct(
        public OwnershipTarget $target,
        public string $version,
        public string $resourceVersion,
        public bool $resolved,
        public array $owners,
    ) {}
}

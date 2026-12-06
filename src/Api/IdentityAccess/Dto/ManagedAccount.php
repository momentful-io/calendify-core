<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Restricted administrative metadata, without address, profile, preferences or credentials. */
final readonly class ManagedAccount
{
    public function __construct(
        public Identity $id,
        public string $username,
        public string $kind,
        public string $state,
        public string $version,
    ) {}
}

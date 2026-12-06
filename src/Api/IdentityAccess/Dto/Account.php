<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** The current interactive account only; no credential/profile/preferences or another-account lookup. */
final readonly class Account
{
    public Identity $id;
    public string $username;
    public string $securityVersion;

    public function __construct(
        Identity $id,
        string $username,
        string $securityVersion,
        public bool $canCreatePublisher = false,
    ) {
        $this->id = $id;
        $this->username = $username;
        $this->securityVersion = $securityVersion;
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Owner-only method reference; no subject, contact, app credentials or provider profile. */
final readonly class LinkedProviderMethod
{
    public function __construct(
        public Identity $id,
        public string $provider,
        public ?string $type,
        public bool $enabled,
        public bool $canReauthenticate,
    ) {}
}

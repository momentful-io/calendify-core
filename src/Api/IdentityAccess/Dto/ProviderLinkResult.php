<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Owner-only result; a changed credential set invalidates existing account sessions. */
final readonly class ProviderLinkResult
{
    public function __construct(public Identity $link, public string $provider, public bool $changed) {}
}

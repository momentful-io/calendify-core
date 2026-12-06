<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Configuration;

use Calendify\Core\Shared\Security\RateLimitPolicy;

/** Policy of the optional REST API only; no keys, callback addresses, credentials or runtime counters. */
final readonly class ApiPolicy
{
    public RateLimitPolicy $rates;

    /** @param array<array-key,mixed> $limits */
    public function __construct(public bool $enabled = false, public bool $humanSessions = false, array $limits = [])
    {
        $this->rates = new RateLimitPolicy($limits);
    }
}

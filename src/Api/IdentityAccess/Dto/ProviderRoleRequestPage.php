<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Bounded provider-request operation results admitted for the current caller. */
final readonly class ProviderRoleRequestPage
{
    /** @param list<ProviderRoleRequest> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

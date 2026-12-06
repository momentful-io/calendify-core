<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Bounded administrative account-operation results admitted for the current operator. */
final readonly class ManagedAccountPage
{
    /** @param list<ManagedAccount> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

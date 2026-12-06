<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Bounded ownership-transfer offer results admitted for the current caller. */
final readonly class OwnershipOfferPage
{
    /** @param list<OwnershipOffer> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

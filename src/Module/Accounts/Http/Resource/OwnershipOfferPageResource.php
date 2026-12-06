<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Dto\OwnershipOfferPage;

final readonly class OwnershipOfferPageResource
{
    /** @param list<OwnershipOfferResource> $items */
    public function __construct(public array $items, public ?string $next) {}

    public static function from(OwnershipOfferPage $page): self
    {
        return new self(
            array_map(OwnershipOfferResource::from(...), $page->items),
            null === $page->next ? null : (string) $page->next,
        );
    }
}

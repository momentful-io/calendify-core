<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequestPage;

final readonly class ProviderRoleRequestPageResource
{
    /** @param list<ProviderRoleRequestResource> $items */
    public function __construct(public array $items, public ?string $next) {}

    public static function from(ProviderRoleRequestPage $page): self
    {
        return new self(
            array_map(ProviderRoleRequestResource::from(...), $page->items),
            null === $page->next ? null : (string) $page->next,
        );
    }
}

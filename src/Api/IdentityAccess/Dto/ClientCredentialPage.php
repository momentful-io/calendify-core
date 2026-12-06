<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current caller's admitted machine-credential management results without credential secrets. */
final readonly class ClientCredentialPage
{
    /** @param list<ClientCredential> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

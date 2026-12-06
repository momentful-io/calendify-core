<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** An admitted profile's public identity/address; never an authorization grant. */
final readonly class ProfileAddress
{
    public function __construct(public Identity $id, public ?string $slug) {}
}

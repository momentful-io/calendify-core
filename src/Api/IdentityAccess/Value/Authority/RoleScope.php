<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

use Calendify\Core\Api\Value\Identity;

/** Closed domain choice describing where a role is attached; it does not independently grant that role. */
final readonly class RoleScope
{
    private function __construct(public string $kind, public ?Identity $id) {}

    public static function global(): self
    {
        return new self('global', null);
    }

    public static function publisher(Identity $id): self
    {
        return new self('publisher', $id);
    }

    public static function publication(Identity $id): self
    {
        return new self('publication', $id);
    }
}

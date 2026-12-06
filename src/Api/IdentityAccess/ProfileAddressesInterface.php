<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ProfileAddress;
use Calendify\Core\Api\Value\Identity;

/** Read the fixed address of a currently admitted account profile. */
interface ProfileAddressesInterface
{
    /** Resolve a fixed public address without granting profile access. */
    public function resolve(?Value\Authority\AuthenticatedAccount $actor, string $slug): ?ProfileAddress;

    /** Read the current account address after profile audience admission. */
    public function get(?Value\Authority\AuthenticatedAccount $actor, Identity $id): ?ProfileAddress;
}

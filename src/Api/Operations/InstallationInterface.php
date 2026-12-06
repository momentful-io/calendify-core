<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface InstallationInterface
{
    public function install(): Identity;

    public function claimFirstAdministrator(Identity $id): AuthenticatedAccount;

    /** Trusted local operator entry, never HTTP authentication. Does not claim or grant. */
    public function existingAdministrator(Identity $id): AuthenticatedAccount;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportResult;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportPublication;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface ItemsInterface
{
    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        ImportPublication $item,
    ): ImportResult;
}

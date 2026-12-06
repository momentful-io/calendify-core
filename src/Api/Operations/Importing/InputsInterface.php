<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface InputsInterface
{
    public function prepare(AuthenticatedAccount $actor, Identity $source, BoundedDocument $document): ImportPlan;
}

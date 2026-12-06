<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface CompletionsInterface
{
    /** A null plan means no missing target, or an already completed request. */
    public function preview(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        BoundedDocument $document,
    ): ?DeletionPlan;

    public function complete(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        BoundedDocument $document,
        ?DeletionPlan $accepted = null,
    ): ImportRunView;
}

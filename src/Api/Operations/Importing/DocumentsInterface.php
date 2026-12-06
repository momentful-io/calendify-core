<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportDocumentResult;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface DocumentsInterface
{
    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $expectedVersion,
        BoundedDocument $document,
    ): ImportDocumentResult;
}

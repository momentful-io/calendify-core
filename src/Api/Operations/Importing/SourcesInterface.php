<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface SourcesInterface
{
    public function register(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $key,
        string $format,
    ): ImportSourceRevision;

    public function current(AuthenticatedAccount $actor, Identity $source): ImportSourceRevision;
}

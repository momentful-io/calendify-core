<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Publishing\Dto\PublicationState;
use Calendify\Core\Api\Value\Identity;

/** Visibility and release state of an existing entry or collection; never authored-object CRUD. */
interface PublicationStateApiInterface
{
    /** @phpstan-impure Current database admission and data can change between calls. */
    public function get(?AuthenticatedAccount $actor, Identity $id): ?PublicationState;

    /** Authorized write metadata for a manager, including one without independent read permission. */
    public function currentVersion(AuthenticatedAccount $actor, Identity $id): PublicationRevision;
}

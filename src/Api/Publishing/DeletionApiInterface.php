<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;

/** Explicit deletion lifecycle, including mixed target families and unavailable installed types. */
interface DeletionApiInterface
{
    public function plan(AuthenticatedAccount $actor, Identity $id, string $locale = 'en'): Dto\DeletionPreview;

    /** Delete the target at its current aggregate revision; Core owns dependent consistency checks. */
    public function deleteOne(AuthenticatedAccount $actor, Identity $id, string $expectedVersion): Dto\DeletionResult;

    /** @param array<string,string> $targets Explicit root UUID -> aggregate revision for a real multi-root deletion. */
    public function deleteMany(AuthenticatedAccount $actor, array $targets): Dto\DeletionResult;
}

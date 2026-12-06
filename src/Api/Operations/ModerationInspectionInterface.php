<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationDto;
use Calendify\Core\Api\Publishing\Dto\PublicationStatus;
use Calendify\Core\Api\Value\Identity;

/** Inspection is a separately authorized/audited workflow, never a normal-read bypass. */
interface ModerationInspectionInterface
{
    public function status(AuthenticatedAccount $actor, Identity $id): PublicationStatus;

    public function inspectHeld(
        AuthenticatedAccount $actor,
        Identity $id,
        string $reason,
        string $locale = 'en',
    ): PublicationDto;
}

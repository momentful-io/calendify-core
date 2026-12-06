<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\PublicationRevision;
use Calendify\Core\Api\Value\Identity;

/** Privileged moderation commands retain their independent current permissions. */
interface ModerationInterface
{
    public function hold(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        string $reason,
    ): PublicationRevision;

    public function release(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        string $reason,
    ): PublicationRevision;

    /** Administrator editorial choice; independent of audience, hold and read permissions. */
    public function setDiscoveryEligibility(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        bool $eligible,
        string $reason,
    ): PublicationRevision;
}

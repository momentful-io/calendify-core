<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutline;
use Calendify\Core\Api\Publishing\Dto\ProgrammeOutlineQuery;
use Calendify\Core\Api\Value\Identity;

/** Authorized undated authored structure; actual dates require a personal start. */
interface ProgrammeReaderInterface
{
    public function read(
        ?AuthenticatedAccount $actor,
        Identity $programme,
        ProgrammeOutlineQuery $query = new ProgrammeOutlineQuery(),
    ): ProgrammeOutline;
}

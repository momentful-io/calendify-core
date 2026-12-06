<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Privacy;

use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;

/** Private erasure-reference keyset; pagination cannot authorize execution or attest plan completeness. @internal */
final readonly class ErasureReferenceCursor
{
    public function __construct(public string $kind, public Identity $id)
    {
        new OwnershipTarget($kind, $id);
    }
}

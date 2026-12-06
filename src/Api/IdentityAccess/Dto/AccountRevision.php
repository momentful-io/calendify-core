<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\Value\Identity;

/** A current account revision or mutation acknowledgment does not expose private account fields. */
final readonly class AccountRevision
{
    public function __construct(public Identity $id, public string $version) {}
}

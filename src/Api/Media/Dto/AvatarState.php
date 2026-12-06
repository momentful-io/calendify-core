<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Value\Identity;

/** Own-avatar result and the containing account aggregate revision. */
final readonly class AvatarState
{
    public function __construct(public Identity $id, public string $version, public bool $hasAvatar) {}
}

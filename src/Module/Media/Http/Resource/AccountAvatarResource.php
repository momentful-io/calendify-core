<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\AvatarState;

final readonly class AccountAvatarResource
{
    public function __construct(public string $id, public string $version, public bool $hasAvatar) {}

    public static function from(AvatarState $state): self
    {
        return new self((string) $state->id, $state->version, $state->hasAvatar);
    }
}

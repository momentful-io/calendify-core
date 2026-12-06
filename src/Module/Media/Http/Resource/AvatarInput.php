<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

final readonly class AvatarInput
{
    public function __construct(public ?string $asset, public ?string $assetVersion = null) {}
}

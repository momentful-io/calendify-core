<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;

/** Owner/explicit media-manager snapshot; storage keys, digests and uploader data stay private. */
final readonly class MediaAsset
{
    public function __construct(
        public Identity $id,
        public string $version,
        public string $state,
        public string $mime,
        public int $byteSize,
        public int $width,
        public int $height,
        public RightsDeclaration $rights,
    ) {}
}

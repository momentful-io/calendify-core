<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current use-authorized picker metadata; no private declaration, uploader or original key. */
final readonly class MediaChoice
{
    public function __construct(
        public Identity $id,
        public string $version,
        public string $state,
        public string $mime,
        public int $width,
        public int $height,
        public bool $previewAvailable,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Image;

/** Oriented dimensions and decoded format; no original bytes or embedded private metadata. */
final readonly class ImageInfo
{
    public function __construct(public string $mime, public int $width, public int $height) {}
}

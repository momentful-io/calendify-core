<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Value;

use Calendify\Core\Api\Exception\InvalidInput;

/** Normalized basis-point rectangle over the correctly oriented original. */
final readonly class Crop
{
    public function __construct(public int $x, public int $y, public int $width, public int $height)
    {
        if ($x < 0 || $y < 0 || $width < 1 || $height < 1 || $x + $width > 10000 || $y + $height > 10000) {
            throw new InvalidInput('media.invalid_crop');
        }
    }
}

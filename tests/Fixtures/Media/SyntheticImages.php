<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Media;

use RuntimeException;

/** Generated raster pixels only; no uploaded, embedded source or third-party image data. */
final class SyntheticImages
{
    public static function png(): string
    {
        $image = imagecreatetruecolor(80, 40);
        if (false === $image) {
            throw new RuntimeException('synthetic.image_allocation_failed');
        }
        imagefilledrectangle($image, 0, 0, 39, 39, 0xFF0000);
        imagefilledrectangle($image, 40, 0, 79, 39, 0x00FF00);
        ob_start();
        try {
            imagepng($image);
            $bytes = ob_get_contents();
            if (false === $bytes) {
                throw new RuntimeException('synthetic.image_encoding_failed');
            }

            return $bytes;
        } finally {
            ob_end_clean();
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Image;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaBytes;
use Calendify\Core\Api\Media\Value\Crop;
use GdImage;
use SensitiveParameter;

/** Bounded raster decoding and metadata-free PNG delivery through maintained PHP GD/EXIF.
 * @internal
 */
final readonly class ImageProcessor
{
    public function __construct(private MediaPolicy $policy = new MediaPolicy())
    {
        if (!\extension_loaded('gd') || !\extension_loaded('exif')) {
            throw new EnvironmentFailure('media.image_runtime_unavailable');
        }
    }

    public function inspect(#[SensitiveParameter] string $bytes): ImageInfo
    {
        [$image, $mime] = $this->load($bytes);

        return new ImageInfo($mime, imagesx($image), imagesy($image));
    }

    /** @return array{GdImage,string} */
    private function load(#[SensitiveParameter] string $bytes): array
    {
        $header = $this->header($bytes);
        $image = @imagecreatefromstring($bytes);
        if (false === $image) {
            throw new InvalidInput('media.invalid_image');
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        if ('image/jpeg' === $header['mime']) {
            $image = $this->orient($image, $this->orientation($bytes));
        }

        return [$image, $header['mime']];
    }

    /** @return array{0:int,1:int,mime:string} */
    private function header(#[SensitiveParameter] string $bytes): array
    {
        if ('' === $bytes || \strlen($bytes) > $this->policy->maxOriginalBytes) {
            throw new InvalidInput('media.invalid_image_size');
        }
        $header = @getimagesizefromstring($bytes);
        if (false === $header
            || !\in_array(
                $header['mime'],
                ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
                true,
            )) {
            throw new InvalidInput('media.unsupported_image');
        }
        $this->dimensions($header[0], $header[1]);

        return [0 => $header[0], 1 => $header[1], 'mime' => $header['mime']];
    }

    private function dimensions(int $width, int $height): void
    {
        if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000
            || $width * $height > $this->policy->maxPixels) {
            throw new InvalidInput('media.image_dimensions_exhausted');
        }
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (\in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, \IMG_FLIP_HORIZONTAL);
        } elseif (4 === $orientation) {
            imageflip($image, \IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            6, 7 => -90,
            5, 8 => 90,
            default => 0,
        };
        if (0 !== $angle) {
            $image = imagerotate($image, $angle, 0) ?: throw new EnvironmentFailure('media.rendition_unavailable');
        }

        return $image;
    }

    private function orientation(#[SensitiveParameter] string $bytes): int
    {
        $stream = fopen('php://temp/maxmemory:10485760', 'w+b');
        if (false === $stream) {
            throw new EnvironmentFailure('media.rendition_unavailable');
        }
        try {
            if (\strlen($bytes) !== fwrite($stream, $bytes) || !rewind($stream)) {
                throw new EnvironmentFailure('media.rendition_unavailable');
            }
            $metadata = @exif_read_data($stream, 'IFD0', true);
            $orientation = false === $metadata ? 1 : ($metadata['IFD0']['Orientation'] ?? 1);
            if (!\is_int($orientation) || $orientation < 1 || $orientation > 8) {
                throw new InvalidInput('media.invalid_orientation');
            }

            return $orientation;
        } finally {
            fclose($stream);
        }
    }

    /** Private prospective replacement, not a file mutation. Preserve every GIF frame; still images
     * become full-size oriented PNG in the same GD pixel representation as current Core delivery.
     * Unsupported animation or an oversized result blocks the affected erasure before replacement.
     */
    public function privacyOriginal(#[SensitiveParameter] string $bytes): MediaBytes
    {
        $header = $this->header($bytes);
        (new StillRasterGuard())->check($bytes, $header['mime']);
        [$image, $mime] = $this->load($bytes);
        if ('image/gif' === $mime) {
            $cleaned = (new GifMetadataFilter())->strip($bytes);
        } else {
            $cleaned = $this->png($image);
            $mime = 'image/png';
            if (\strlen($cleaned) > $this->policy->maxOriginalBytes) {
                throw new OperationFailed('media.privacy_replacement_too_large');
            }
        }

        return new MediaBytes($cleaned, $mime, imagesx($image), imagesy($image));
    }

    private function png(GdImage $image): string
    {
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new EnvironmentFailure('media.rendition_unavailable');
            }
            $bytes = ob_get_contents();
            if (false === $bytes || '' === $bytes) {
                throw new EnvironmentFailure('media.rendition_unavailable');
            }

            return $bytes;
        } finally {
            ob_end_clean();
        }
    }

    /** GIF previews are explicitly static first-frame previews; the private original is preserved. */
    public function render(
        #[SensitiveParameter] string $bytes,
        int $maximumSize,
        ?Crop $crop = null,
        bool $square = false,
    ): string {
        if ($maximumSize < 1 || $maximumSize > 2048) {
            throw new InvalidInput('media.invalid_rendition_size');
        }
        [$image] = $this->load($bytes);
        [$x, $y, $width, $height] = $this->rectangle($image, $crop, $square);
        $scale = min($maximumSize / $width, $maximumSize / $height);
        if (!$square) {
            $scale = min(1.0, $scale);
        }
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        if (false === $target) {
            throw new EnvironmentFailure('media.rendition_unavailable');
        }
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        if (false === $transparent) {
            throw new EnvironmentFailure('media.rendition_unavailable');
        }
        imagefill($target, 0, 0, $transparent);
        imagecopyresampled($target, $image, 0, 0, $x, $y, $targetWidth, $targetHeight, $width, $height);
        $result = $this->png($target);

        return $result;
    }

    /** @return array{int,int,int,int} */
    private function rectangle(GdImage $image, ?Crop $crop, bool $square): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $x = null === $crop ? 0 : min($width - 1, (int) floor($width * $crop->x / 10000));
        $y = null === $crop ? 0 : min($height - 1, (int) floor($height * $crop->y / 10000));
        $width = null === $crop ? $width : max(1, min($width - $x, (int) round($width * $crop->width / 10000)));
        $height = null === $crop ? $height : max(1, min($height - $y, (int) round($height * $crop->height / 10000)));
        if ($square) {
            $side = min($width, $height);
            $x += (int) floor(($width - $side) / 2);
            $y += (int) floor(($height - $side) / 2);
            $width = $height = $side;
        }

        return [$x, $y, $width, $height];
    }
}

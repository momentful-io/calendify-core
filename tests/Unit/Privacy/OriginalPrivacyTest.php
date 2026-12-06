<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Privacy;

use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Media\Image\StillRasterGuard;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Unit\Media\ImageProcessorTest;
use DomainException;
use GdImage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OriginalPrivacyTest extends TestCase
{
    public function testFullSizePngPixelsSurviveWhilePrivateTextAndTrailingBytesDisappear(): void
    {
        $source = SyntheticImages::png();
        $private = 'Unrelated uploader private sentinel';
        $source = substr($source, 0, -12) . $this->chunk('tEXt', 'Owner' . "\0" . $private) . substr($source, -12)
            . $private;
        $clean = (new ImageProcessor())->privacyOriginal($source);
        self::assertSame(['image/png', 80, 40], [$clean->mime, $clean->width, $clean->height]);
        self::assertStringNotContainsString($private, $clean->content());
        $image = imagecreatefromstring($clean->content());
        self::assertInstanceOf(GdImage::class, $image);
        self::assertSame(0xFF0000, imagecolorat($image, 10, 10) & 0xFFFFFF);
        self::assertSame(0x00FF00, imagecolorat($image, 60, 10) & 0xFFFFFF);
        $this->expectExceptionMessage('media.binary_serialization_forbidden');
        serialize($clean);
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', \strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** @param list<string> $corners */
    #[DataProviderExternal(ImageProcessorTest::class, 'orientations')]
    public function testPrivateJpegExifAndCommentAreRemovedWithAllOrientationCornerMappings(
        int $orientation,
        array $corners,
    ): void {
        $image = imagecreatetruecolor(80, 40);
        self::assertInstanceOf(GdImage::class, $image);
        imagefilledrectangle($image, 0, 0, 39, 19, 0xFF0000);
        imagefilledrectangle($image, 40, 0, 79, 19, 0x00FF00);
        imagefilledrectangle($image, 0, 20, 39, 39, 0x0000FF);
        imagefilledrectangle($image, 40, 20, 79, 39, 0xFFFF00);
        $source = $this->encode($image, true);
        $tiff = 'II' . pack('vVv', 42, 8, 1) . pack('vvVv', 0x0112, 3, 1, $orientation) . "\0\0" . pack('V', 0);
        $exif = "Exif\0\0" . $tiff;
        $comment = 'Private JPEG creator sentinel';
        $source = substr($source, 0, 2) . "\xFF\xE1" . pack('n', \strlen($exif) + 2) . $exif . "\xFF\xFE" . pack(
            'n',
            \strlen($comment) + 2,
        ) . $comment . substr($source, 2);
        $clean = (new ImageProcessor())->privacyOriginal($source);
        self::assertSame($orientation < 5 ? [80, 40] : [40, 80], [$clean->width, $clean->height]);
        self::assertSame('image/png', $clean->mime);
        self::assertStringNotContainsString($comment, $clean->content());
        self::assertStringNotContainsString("Exif\0\0", $clean->content());
        $decoded = imagecreatefromstring($clean->content());
        self::assertInstanceOf(GdImage::class, $decoded);
        $points = [
            [5, 5],
            [imagesx($decoded) - 6, 5],
            [5, imagesy($decoded) - 6],
            [imagesx($decoded) - 6, imagesy($decoded) - 6],
        ];
        $colors = ['A' => [255, 0, 0], 'B' => [0, 255, 0], 'C' => [0, 0, 255], 'D' => [255, 255, 0]];
        foreach ($points as $index => [$x, $y]) {
            $pixel = imagecolorat($decoded, $x, $y);
            self::assertIsInt($pixel);
            $channels = imagecolorsforindex($decoded, $pixel);
            foreach (['red', 'green', 'blue'] as $channel => $name) {
                self::assertEqualsWithDelta($colors[$corners[$index]][$channel], $channels[$name], 10);
            }
        }
    }

    private function encode(GdImage $image, bool $jpeg = false, int $quality = 100): string
    {
        ob_start();
        try {
            $ok = $jpeg ? imagejpeg($image, null, $quality) : imagepng($image);
            self::assertTrue($ok);
            $bytes = ob_get_contents();
            self::assertIsString($bytes);

            return $bytes;
        } finally {
            ob_end_clean();
        }
    }

    public function testGifReplacementRetainsBothFramesAndLoopingInsteadOfAStaticPreview(): void
    {
        $header = 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\xFF\x00\x00\x00\xFF\x00";
        $descriptor = "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02";
        $first = $descriptor . "\x44\x01\x00";
        $second = $descriptor . "\x4C\x01\x00";
        $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        $comment = "\x21\xFE\x07Private\x00";
        $source = $header . $loop . $first . $comment . $second . "\x3B";
        $clean = (new ImageProcessor())->privacyOriginal($source);
        self::assertSame(['image/gif', 1, 1], [$clean->mime, $clean->width, $clean->height]);
        self::assertSame($header . $loop . $first . $second . "\x3B", $clean->content());
    }

    public function testAnnouncedApngCannotBeSilentlyReplacedByItsFirstFrame(): void
    {
        $source = SyntheticImages::png();
        $animated = substr($source, 0, 33) . $this->chunk('acTL', pack('NN', 2, 0)) . substr($source, 33);
        $this->expectExceptionMessage('media.privacy_animation_unsupported');
        (new ImageProcessor())->privacyOriginal($animated);
    }

    public function testWebpAnimationFlagsOrFrameChunksAreRejectedByTheStillRewriteGuard(): void
    {
        foreach (
            [
                'VP8X' . pack('V', 10) . "\x02" . str_repeat("\0", 9),
                'ANIM' . pack('V', 6) . str_repeat("\0", 6),
                'ANMF' . pack('V', 0),
            ] as $chunk
        ) {
            $bytes = 'RIFF' . pack('V', 4 + \strlen($chunk)) . 'WEBP' . $chunk;
            try {
                (new StillRasterGuard())->check($bytes, 'image/webp');
                self::fail('An animation envelope must not be treated as a still image.');
            } catch (DomainException $failure) {
                self::assertSame('media.privacy_animation_unsupported', $failure->getMessage());
            }
        }
    }

    public function testTransparentAlphaSurvivesStillImageNormalization(): void
    {
        $image = imagecreatetruecolor(2, 1);
        self::assertInstanceOf(GdImage::class, $image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        $partial = imagecolorallocatealpha($image, 255, 0, 0, 64);
        self::assertIsInt($transparent);
        self::assertIsInt($partial);
        imagesetpixel($image, 0, 0, $transparent);
        imagesetpixel($image, 1, 0, $partial);
        $clean = (new ImageProcessor())->privacyOriginal($this->encode($image));
        $decoded = imagecreatefromstring($clean->content());
        self::assertInstanceOf(GdImage::class, $decoded);
        self::assertSame(127, (imagecolorat($decoded, 0, 0) >> 24) & 0x7F);
        self::assertSame(64, (imagecolorat($decoded, 1, 0) >> 24) & 0x7F);
    }

    public function testOversizedFullSizeReplacementFailsBeforeReturningAnyReplacement(): void
    {
        $image = imagecreatetruecolor(128, 128);
        self::assertInstanceOf(GdImage::class, $image);
        for ($y = 0; $y < 128; ++$y) {
            for ($x = 0; $x < 128; ++$x) {
                imagesetpixel($image, $x, $y, (($x * 983 + $y * 571) * 65537) & 0xFFFFFF);
            }
        }
        $source = $this->encode($image, true, 1);
        self::assertLessThanOrEqual(2048, \strlen($source));
        $this->expectExceptionMessage('media.privacy_replacement_too_large');
        (new ImageProcessor(new MediaPolicy(maxOriginalBytes: 2048)))->privacyOriginal($source);
    }

    #[TestWith(['Private WebP uploader sentinel'])]
    #[TestWith(['Private WebP uploader sentinel!'])]
    public function testStaticWebpWithPrivateMetadataBecomesFullSizePng(string $private): void
    {
        $image = imagecreatefromstring(SyntheticImages::png());
        self::assertInstanceOf(GdImage::class, $image);
        ob_start();
        try {
            self::assertTrue(imagewebp($image, null, 100));
            $encoded = ob_get_contents();
            self::assertIsString($encoded);
        } finally {
            ob_end_clean();
        }
        $extended = 'VP8X' . pack('V', 10) . "\x08\0\0\0" . substr(pack('V', 79), 0, 3) . substr(pack('V', 39), 0, 3);
        $metadata = 'EXIF' . pack('V', \strlen($private)) . $private . (\strlen($private) % 2 ? "\0" : '');
        $payload = 'WEBP' . $extended . substr($encoded, 12) . $metadata;
        $source = 'RIFF' . pack('V', \strlen($payload)) . $payload;
        $clean = (new ImageProcessor())->privacyOriginal($source);
        self::assertSame(['image/png', 80, 40], [$clean->mime, $clean->width, $clean->height]);
        self::assertStringNotContainsString($private, $clean->content());
        $decoded = imagecreatefromstring($clean->content());
        self::assertInstanceOf(GdImage::class, $decoded);
        foreach ([[10, [255, 0, 0]], [60, [0, 255, 0]]] as [$x, $expected]) {
            $pixel = imagecolorat($decoded, $x, 10);
            self::assertIsInt($pixel);
            $actual = imagecolorsforindex($decoded, $pixel);
            foreach (['red', 'green', 'blue'] as $index => $channel) {
                self::assertEqualsWithDelta($expected[$index], $actual[$channel], 5);
            }
        }
    }

    public function testTruncatedOrOversizedChunkFramingIsRejectedWithoutReadingBeyondTheInput(): void
    {
        $cases = [
            ['image/png', "\x89PNG\r\n\x1A\n" . pack('N', 0xFFFFFFFF) . 'tEXt' . "\0\0\0\0"],
            ['image/png', "\x89PNG\r\n\x1A\n" . pack('N', 0) . 'tEXt' . "\0\0\0\0"],
            ['image/webp', 'RIFF' . pack('V', 0xFFFFFFFF) . 'WEBP'],
            ['image/webp', 'RIFF' . pack('V', 12) . 'WEBPVP8X' . pack('V', 1000)],
            ['image/webp', 'RIFF' . pack('V', 5) . 'WEBPX'],
        ];
        foreach ($cases as [$mime, $bytes]) {
            try {
                (new StillRasterGuard())->check($bytes, $mime);
                self::fail('Malformed chunk bounds must be rejected.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('media.invalid_image', $failure->getMessage());
            }
        }
    }
}

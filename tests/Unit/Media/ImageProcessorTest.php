<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Media;

use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use GdImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageProcessorTest extends TestCase
{
    /** @return iterable<int,array{int,list<string>}> */
    public static function orientations(): iterable
    {
        yield [1, ['A', 'B', 'C', 'D']];
        yield [2, ['B', 'A', 'D', 'C']];
        yield [3, ['D', 'C', 'B', 'A']];
        yield [4, ['C', 'D', 'A', 'B']];
        yield [5, ['A', 'C', 'B', 'D']];
        yield [6, ['C', 'A', 'D', 'B']];
        yield [7, ['D', 'B', 'C', 'A']];
        yield [8, ['B', 'D', 'A', 'C']];
    }

    public function testSquareAvatarAndContextualCropUseActualPixelsWithoutOriginalMetadata(): void
    {
        $source = $this->picture();
        $processor = new ImageProcessor();
        $info = $processor->inspect($source);
        self::assertSame([80, 40, 'image/png'], [$info->width, $info->height, $info->mime]);
        $avatar = $processor->render($source . 'invented private trailing metadata', 32, square: true);
        $image = imagecreatefromstring($avatar);
        self::assertInstanceOf(GdImage::class, $image);
        self::assertSame([32, 32], [imagesx($image), imagesy($image)]);
        self::assertStringNotContainsString('invented private trailing metadata', $avatar);
        $cropped = imagecreatefromstring($processor->render($source, 100, new Crop(5000, 0, 5000, 10000)));
        self::assertInstanceOf(GdImage::class, $cropped);
        self::assertSame([40, 40], [imagesx($cropped), imagesy($cropped)]);
        self::assertSame(0x00FF00, imagecolorat($cropped, 5, 5) & 0xFFFFFF);
        self::assertSame(0xFFFF00, imagecolorat($cropped, 5, 35) & 0xFFFFFF);
    }

    private function picture(bool $jpeg = false): string
    {
        $image = imagecreatetruecolor(80, 40);
        self::assertInstanceOf(GdImage::class, $image);
        imagefilledrectangle($image, 0, 0, 39, 19, 0xFF0000);
        imagefilledrectangle($image, 40, 0, 79, 19, 0x00FF00);
        imagefilledrectangle($image, 0, 20, 39, 39, 0x0000FF);
        imagefilledrectangle($image, 40, 20, 79, 39, 0xFFFF00);
        ob_start();
        try {
            $jpeg ? imagejpeg($image, null, 100) : imagepng($image);
            $bytes = ob_get_contents();
            self::assertIsString($bytes);

            return $bytes;
        } finally {
            ob_end_clean();
        }
    }

    /** @param list<string> $corners */
    #[DataProvider('orientations')]
    public function testAllExifOrientationsPreserveTheCorrectCornerPixels(int $orientation, array $corners): void
    {
        $source = $this->picture(true);
        $tiff = 'II' . pack('vVv', 42, 8, 1) . pack('vvVv', 0x0112, 3, 1, $orientation) . "\0\0" . pack('V', 0);
        $exif = "Exif\0\0" . $tiff;
        $source = substr($source, 0, 2) . "\xff\xe1" . pack('n', \strlen($exif) + 2) . $exif . substr($source, 2);
        $processor = new ImageProcessor();
        $info = $processor->inspect($source);
        $expectedSize = $orientation < 5 ? [80, 40] : [40, 80];
        self::assertSame($expectedSize, [$info->width, $info->height]);
        $bytes = $processor->render($source, 80);
        self::assertStringNotContainsString("Exif\0\0", $bytes);
        $image = imagecreatefromstring($bytes);
        self::assertInstanceOf(GdImage::class, $image);
        $points = [
            [5, 5],
            [imagesx($image) - 6, 5],
            [5, imagesy($image) - 6],
            [imagesx($image) - 6, imagesy($image) - 6],
        ];
        $colors = ['A' => [255, 0, 0], 'B' => [0, 255, 0], 'C' => [0, 0, 255], 'D' => [255, 255, 0]];
        foreach ($points as $index => [$x, $y]) {
            $colorIndex = imagecolorat($image, $x, $y);
            self::assertIsInt($colorIndex);
            $color = imagecolorsforindex($image, $colorIndex);
            foreach (['red', 'green', 'blue'] as $channel => $field) {
                self::assertEqualsWithDelta($colors[$corners[$index]][$channel], $color[$field], 10);
            }
        }
    }

    public function testConfiguredPixelLimitRejectsAnOtherwiseValidImage(): void
    {
        $this->expectExceptionMessage('media.image_dimensions_exhausted');
        (new ImageProcessor(new MediaPolicy(maxPixels: 100)))->inspect($this->picture());
    }

    public function testExecutableVectorInputCannotBecomeAnImage(): void
    {
        $this->expectExceptionMessage('media.unsupported_image');
        (new ImageProcessor())->inspect('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    }
}

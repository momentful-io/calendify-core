<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Media;

use Calendify\Core\Module\Media\Image\GifMetadataFilter;
use GdImage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GifMetadataFilterTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalid(): iterable
    {
        yield 'truncated header' => ['GIF89a'];
        yield 'wrong magic' => ['NOTGIF' . substr(self::header(), 6) . self::frame() . "\x3B"];
        yield 'zero canvas' => ['GIF89a' . pack('vvCCC', 0, 1, 0, 0, 0) . self::frame() . "\x3B"];
        yield 'unknown marker' => [self::header() . "\x2D\x3B"];
        yield 'missing image' => [self::header() . "\x3B"];
        yield 'truncated descriptor' => [self::header() . "\x2C\x00"];
        yield 'frame beyond canvas' => [
            self::header() . "\x2C" . pack('vvvvC', 0, 0, 2, 1, 0) . "\x02\x02\x44\x01\x00\x3B",
        ];
        yield 'invalid code size' => [
            self::header() . "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x01\x02\x44\x01\x00\x3B",
        ];
        yield 'truncated image block' => [self::header() . substr(self::frame(), 0, -1)];
        yield 'control wrong size' => [self::header() . "\x21\xF9\x03\0\0\0\0" . self::frame() . "\x3B"];
        yield 'control bad terminator' => [self::header() . "\x21\xF9\x04\0\0\0\0\x01" . self::frame() . "\x3B"];
        yield 'duplicate controls' => [self::header() . self::control(1) . self::control(2) . self::frame() . "\x3B"];
        yield 'invalid app header' => [self::header() . "\x21\xFF\x0AX" . self::frame() . "\x3B"];
        yield 'private bytes in loop block' => [
            self::header() . "\x21\xFF\x0BNETSCAPE2.0\x06\x01\0\0PII\0" . self::frame() . "\x3B",
        ];
        yield 'duplicate loop blocks' => [self::header() . self::loop() . self::loop() . self::frame() . "\x3B"];
        yield 'unknown extension' => [self::header() . "\x21\xEF\0" . self::frame() . "\x3B"];
        yield 'missing trailer' => [self::header() . self::frame()];
    }

    public function testPrivateCommentsApplicationsAndTrailingBytesAreRemovedWithoutChangingAnimation(): void
    {
        $header = self::header();
        $loop = self::loop();
        $first = self::control(3) . self::frame();
        $second = self::control(17) . self::frame(true);
        $private = 'Private uploader sentinel';
        $comment = "\x21\xFE" . \chr(\strlen($private)) . $private . "\0";
        $application = "\x21\xFF\x0BPRIVATE0001" . \chr(\strlen($private)) . $private . "\0";
        $source = $header . $comment . $loop . $first . $application . $second . "\x3B" . $private;
        $expected = $header . $loop . $first . $second . "\x3B";
        $cleaned = (new GifMetadataFilter())->strip($source);
        self::assertSame($expected, $cleaned);
        self::assertStringNotContainsString($private, $cleaned);
        // Independent decoder verification of the two unchanged compressed frame payloads.
        foreach ([false => 0xFF0000, true => 0x00FF00] as $green => $expectedPixel) {
            $image = imagecreatefromstring($header . self::frame((bool) $green) . "\x3B");
            self::assertInstanceOf(GdImage::class, $image);
            $index = imagecolorat($image, 0, 0);
            self::assertIsInt($index);
            $color = imagecolorsforindex($image, $index);
            self::assertSame($expectedPixel, ($color['red'] << 16) | ($color['green'] << 8) | $color['blue']);
        }
        self::assertSame($cleaned, (new GifMetadataFilter())->strip($cleaned));
    }

    private static function header(): string
    {
        return 'GIF89a' . pack('vvCCC', 1, 1, 0x80, 0, 0) . "\xFF\x00\x00\x00\xFF\x00";
    }

    private static function loop(string $name = 'NETSCAPE2.0', int $count = 0): string
    {
        return "\x21\xFF\x0B" . $name . "\x03\x01" . pack('v', $count) . "\x00";
    }

    private static function control(int $delay): string
    {
        return "\x21\xF9\x04\x04" . pack('v', $delay) . "\x00\x00";
    }

    private static function frame(bool $green = false): string
    {
        return "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0) . "\x02\x02" . ($green ? "\x4C" : "\x44") . "\x01\x00";
    }

    public function testFiniteAndAlternativeLoopCountsAndPlainTextGraphicDataArePreserved(): void
    {
        $text = "\x21\x01\x0C" . pack('vvvvCCCC', 0, 0, 1, 1, 1, 1, 0, 1) . "\x03ABC\0";
        foreach (['NETSCAPE2.0', 'ANIMEXTS1.0'] as $name) {
            $source = self::header() . self::loop($name, 65535) . self::control(9) . $text . self::control(7)
                . self::frame() . "\x3B";
            self::assertSame($source, (new GifMetadataFilter())->strip($source));
        }
    }

    public function testInterlacedLocalPaletteFrameAndGraphicControlBitsRemainExact(): void
    {
        $local = "\x2C" . pack('vvvvC', 0, 0, 1, 1, 0xC0) . "\x00\x00\xFF\xFF\xFF\x00\x02\x02\x44\x01\x00";
        $control = "\x21\xF9\x04\x09" . pack('v', 65535) . "\x01\x00";
        $source = self::header() . $control . $local . "\x3B";
        self::assertSame($source, (new GifMetadataFilter())->strip($source));
    }

    #[DataProvider('invalid')]
    public function testMalformedOrUnsupportedContainerIsRejected(string $bytes): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new GifMetadataFilter())->strip($bytes);
    }
}

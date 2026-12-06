<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Image;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;

/** Strip non-rendering comments/application metadata without decoding/re-encoding image frames.
 * Preserve graphic blocks, palettes, compressed pixels, timing/disposal/transparency and exact loop count.
 *
 * @internal
 */
final readonly class GifMetadataFilter
{
    public function strip(#[SensitiveParameter] string $bytes): string
    {
        if (\strlen($bytes) > 52428800) {
            throw new InvalidInput('media.invalid_image_size');
        }
        $cursor = new GifCursor($bytes);
        [$output, $width, $height] = $this->header($cursor);
        $control = '';
        $images = 0;
        $loop = false;
        while (true) {
            $marker = $cursor->byte();
            if (0x3B === $marker) {
                if (0 === $images) {
                    throw new InvalidInput('media.invalid_gif');
                }

                return $output . "\x3B";
            }
            if (0x2C === $marker) {
                $output .= $control . "\x2C" . $this->image($cursor, $width, $height);
                $control = '';
                ++$images;
                continue;
            }
            if (0x21 !== $marker) {
                throw new InvalidInput('media.invalid_gif');
            }
            [$extension, $control, $loop] = $this->applyExtension($cursor, $control, $loop);
            $output .= $extension;
        }
    }

    /** @return array{string,int,int} */
    private function header(GifCursor $cursor): array
    {
        $header = $cursor->take(13);
        if (!\in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            throw new InvalidInput('media.invalid_gif');
        }
        $width = $this->word($header, 6);
        $height = $this->word($header, 8);
        if (0 === $width || 0 === $height) {
            throw new InvalidInput('media.invalid_gif');
        }

        return [$header . $this->palette($cursor, \ord($header[10])), $width, $height];
    }

    private function word(string $bytes, int $offset): int
    {
        return \ord($bytes[$offset]) + (\ord($bytes[$offset + 1]) << 8);
    }

    private function palette(GifCursor $cursor, int $packed): string
    {
        return 0 === ($packed & 0x80) ? '' : $cursor->take(3 * (1 << (($packed & 7) + 1)));
    }

    private function image(GifCursor $cursor, int $width, int $height): string
    {
        $start = $cursor->position();
        $descriptor = $cursor->take(9);
        $imageWidth = $this->word($descriptor, 4);
        $imageHeight = $this->word($descriptor, 6);
        if (0 === $imageWidth || 0 === $imageHeight || $this->word($descriptor, 0) > $width - $imageWidth
            || $this->word($descriptor, 2) > $height - $imageHeight) {
            throw new InvalidInput('media.invalid_gif');
        }
        $this->palette($cursor, \ord($descriptor[8]));
        $codeSize = $cursor->byte();
        if ($codeSize < 2 || $codeSize > 8) {
            throw new InvalidInput('media.invalid_gif');
        }
        $cursor->subblocks();

        return $cursor->since($start);
    }

    /** @return array{string,string,bool} */
    private function applyExtension(GifCursor $cursor, string $control, bool $loop): array
    {
        [$label, $extension] = $this->extension($cursor);
        if (0xF9 === $label) {
            if ('' !== $control) {
                throw new InvalidInput('media.unsupported_gif_structure');
            }

            return ['', $extension, $loop];
        }
        if (0x01 === $label) {
            // Plain text is a graphic rendering block, not a comment.
            return [$control . $extension, '', $loop];
        }
        if ('' === $extension) {
            return ['', $control, $loop];
        }
        if ($loop) {
            throw new InvalidInput('media.unsupported_gif_loop');
        }

        return [$extension, $control, true];
    }

    /** @return array{int,string} */
    private function extension(GifCursor $cursor): array
    {
        $start = $cursor->position();
        $label = $cursor->byte();
        $block = match ($label) {
            0xF9 => $this->control($cursor),
            0x01 => $this->text($cursor),
            0xFF => $this->application($cursor),
            0xFE => $this->comment($cursor),
            default => throw new InvalidInput('media.unsupported_gif_extension'),
        };

        return [$label, $block ? "\x21" . $cursor->since($start) : ''];
    }

    private function control(GifCursor $cursor): bool
    {
        if (4 !== $cursor->byte()) {
            throw new InvalidInput('media.invalid_gif');
        }
        $cursor->take(4);
        if (0 !== $cursor->byte()) {
            throw new InvalidInput('media.invalid_gif');
        }

        return true;
    }

    private function text(GifCursor $cursor): bool
    {
        if (12 !== $cursor->byte()) {
            throw new InvalidInput('media.invalid_gif');
        }
        $cursor->take(12);
        $cursor->subblocks();

        return true;
    }

    private function application(GifCursor $cursor): bool
    {
        if (11 !== $cursor->byte()) {
            throw new InvalidInput('media.invalid_gif');
        }
        $name = $cursor->take(11);
        $start = $cursor->position();
        $cursor->subblocks();
        if (!\in_array($name, ['NETSCAPE2.0', 'ANIMEXTS1.0'], true)) {
            return false;
        }
        $data = $cursor->since($start);
        if (5 !== \strlen($data) || "\x03\x01" !== substr($data, 0, 2) || "\0" !== $data[4]) {
            throw new InvalidInput('media.unsupported_gif_loop');
        }

        return true;
    }

    private function comment(GifCursor $cursor): bool
    {
        $cursor->subblocks();

        return false;
    }
}

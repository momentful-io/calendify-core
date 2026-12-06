<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Image;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use SensitiveParameter;

/** Detect animation before a still-image rewrite; GD remains the decoder, this only walks chunk framing.
 * @internal
 */
final readonly class StillRasterGuard
{
    public function check(#[SensitiveParameter] string $bytes, string $mime): void
    {
        if ('image/png' === $mime) {
            $this->png($bytes);
        } elseif ('image/webp' === $mime) {
            $this->webp($bytes);
        }
    }

    private function png(#[SensitiveParameter] string $bytes): void
    {
        $offset = 8;
        while ($offset + 12 <= \strlen($bytes)) {
            $length = $this->number(substr($bytes, $offset, 4), 'N');
            if ($length > \strlen($bytes) - $offset - 12) {
                throw new InvalidInput('media.invalid_image');
            }
            $type = substr($bytes, $offset + 4, 4);
            if (\in_array($type, ['acTL', 'fcTL', 'fdAT'], true)) {
                throw new OperationFailed('media.privacy_animation_unsupported');
            }
            if ('IEND' === $type && 0 === $length) {
                return;
            }
            $offset += $length + 12;
        }
        throw new InvalidInput('media.invalid_image');
    }

    private function number(string $bytes, string $format): int
    {
        $value = unpack($format . 'value', $bytes);
        if (false === $value) {
            throw new InvalidInput('media.invalid_image');
        }

        return (int) $value['value'];
    }

    private function webp(#[SensitiveParameter] string $bytes): void
    {
        if (\strlen($bytes) < 12) {
            throw new InvalidInput('media.invalid_image');
        }
        $end = $this->number(substr($bytes, 4, 4), 'V') + 8;
        if ($end > \strlen($bytes) || $end < 12) {
            throw new InvalidInput('media.invalid_image');
        }
        $offset = 12;
        while ($offset + 8 <= $end) {
            $type = substr($bytes, $offset, 4);
            $length = $this->number(substr($bytes, $offset + 4, 4), 'V');
            if ($length > $end - $offset - 8) {
                throw new InvalidInput('media.invalid_image');
            }
            $this->webpAnimation($bytes, $offset, $type, $length);
            $offset += 8 + $length + ($length % 2);
        }
        if ($offset !== $end) {
            throw new InvalidInput('media.invalid_image');
        }
    }

    private function webpAnimation(#[SensitiveParameter] string $bytes, int $offset, string $type, int $length): void
    {
        if (\in_array($type, ['ANIM', 'ANMF'], true)
            || ('VP8X' === $type && $length > 0
                && 0 !== (\ord(
                    $bytes[$offset + 8],
                ) & 0x02))) {
            throw new OperationFailed('media.privacy_animation_unsupported');
        }
    }
}

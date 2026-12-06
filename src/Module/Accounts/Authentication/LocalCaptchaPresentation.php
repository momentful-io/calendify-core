<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Integration\Contract\IdentityAccess\CaptchaPresentation;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\CaptchaMedia;
use SensitiveParameter;

/** Local PNG challenge image; no external binary or network service.
 * @internal
 */
final class LocalCaptchaPresentation implements CaptchaPresentation
{
    public function render(#[SensitiveParameter] string $digits, string $locale): CaptchaMedia
    {
        if (!preg_match('/\A[0-9]{6}\z/', $digits) || !\in_array($locale, ['en', 'de'], true)) {
            throw new InvalidInput('captcha.invalid_presentation');
        }
        if (!\function_exists('imagecreatetruecolor')) {
            throw new EnvironmentFailure(
                'captcha.presentation_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return new CaptchaMedia($this->image($digits));
    }

    private function image(#[SensitiveParameter] string $digits): string
    {
        $image = imagecreatetruecolor(280, 88);
        if (false === $image) {
            throw new EnvironmentFailure(
                'captcha.presentation_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
        $background = 0xF7F9FB;
        imagefill($image, 0, 0, $background);
        for ($line = 0; $line < 12; ++$line) {
            imageline(
                $image,
                random_int(0, 279),
                random_int(0, 87),
                random_int(0, 279),
                random_int(0, 87),
                (random_int(180, 220) << 16) | (random_int(180, 220) << 8) | random_int(180, 220),
            );
        }
        foreach (str_split($digits) as $index => $digit) {
            $glyph = imagecreatetruecolor(14, 20);
            if (false === $glyph) {
                throw new EnvironmentFailure(
                    'captcha.presentation_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            imagefill($glyph, 0, 0, $background);
            imagestring(
                $glyph,
                5,
                2,
                2,
                $digit,
                (random_int(15, 60) << 16) | (random_int(30, 65) << 8) | random_int(40, 85),
            );
            $scaled = imagescale($glyph, 42, 60);
            $rotated = false === $scaled ? false : imagerotate($scaled, random_int(-14, 14), $background);
            if (false === $rotated) {
                throw new EnvironmentFailure(
                    'captcha.presentation_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            imagecopy($image, $rotated, 6 + $index * 44, random_int(4, 12), 0, 0, imagesx($rotated), imagesy($rotated));
        }
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new EnvironmentFailure(
                    'captcha.presentation_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}

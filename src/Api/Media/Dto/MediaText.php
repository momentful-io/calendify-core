<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Exception\InvalidInput;

/** Null inherits; an explicit empty string remains empty. All fields are plain text. */
final readonly class MediaText
{
    public const int MAX_LOCALE_LENGTH = 35;
    public const int MAX_ALT_LENGTH = 1000;
    public const int MAX_CAPTION_LENGTH = 4000;
    public const int MAX_CREDIT_LENGTH = 255;

    public function __construct(
        public string $locale,
        public ?string $alt = null,
        public ?string $caption = null,
        public ?string $credit = null,
    ) {
        if (\strlen($locale) > self::MAX_LOCALE_LENGTH
            || !preg_match(
                '/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/',
                $locale,
            )) {
            throw new InvalidInput('media.invalid_locale');
        }
        foreach (
            [
                [$alt, self::MAX_ALT_LENGTH],
                [$caption, self::MAX_CAPTION_LENGTH],
                [$credit, self::MAX_CREDIT_LENGTH],
            ] as [$value, $maximum]
        ) {
            if (null !== $value
                && (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $maximum
                    || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value))) {
                throw new InvalidInput('media.invalid_text');
            }
        }
    }
}

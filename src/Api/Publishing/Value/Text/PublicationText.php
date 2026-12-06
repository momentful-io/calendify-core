<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Text;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;

/** One explicit localized replacement; null inherits optional fields, empty overrides them. */
final readonly class PublicationText
{
    public function __construct(
        public string $locale,
        public string $title,
        #[SensitiveParameter] public ?string $summary = null,
        #[SensitiveParameter] public ?string $body = null,
    ) {
        if (!preg_match('/\A[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/', $locale) || \strlen($locale) > 35
            || '' === trim($title)
            || !$this->valid($title, 255)
            || !$this->valid($summary, 4000)
            || !$this->valid($body, 1000000)) {
            throw new InvalidInput('publication.invalid_text');
        }
    }

    private function valid(?string $text, int $length): bool
    {
        return null === $text
            || (mb_check_encoding($text, 'UTF-8') && mb_strlen($text, 'UTF-8') <= $length
                && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text));
    }
}

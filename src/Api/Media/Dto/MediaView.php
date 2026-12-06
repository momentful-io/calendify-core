<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Api\Value\Identity;

/** Already authorized contextual presentation. No original/source/rights-note/uploader payload. */
final readonly class MediaView
{
    public function __construct(
        public Identity $id,
        public string $slot,
        public string $locale,
        public string $alt,
        public ?string $caption,
        public ?string $credit,
        public string $license,
        public string $rightsHolder,
        public int $width,
        public int $height,
        public ?RequiredAttribution $requiredAttribution = null,
    ) {}
}

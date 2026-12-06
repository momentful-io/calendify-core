<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Api\Value\Identity;

/** Input assigning or removing one media placement with its locale, crop and optional text overrides. */
final readonly class MediaUseInput
{
    public function __construct(
        public Identity $asset,
        public string $assetVersion,
        public string $slot,
        public MediaText $text,
        public ?Crop $crop = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_.-]{0,95}\z/', $slot) || null !== $text->credit) {
            throw new InvalidInput('media.invalid_use');
        }
    }
}

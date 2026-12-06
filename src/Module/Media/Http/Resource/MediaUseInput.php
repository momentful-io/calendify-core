<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Api\Value\Identity;

final readonly class MediaUseInput
{
    public function __construct(
        public string $asset,
        public string $assetVersion,
        public string $slot,
        public string $locale,
        public ?string $alt = null,
        public ?string $caption = null,
        public ?Crop $crop = null,
    ) {}

    public function value(): \Calendify\Core\Api\Media\Dto\MediaUseInput
    {
        return new \Calendify\Core\Api\Media\Dto\MediaUseInput(
            Identity::fromString($this->asset),
            $this->assetVersion,
            $this->slot,
            new MediaText($this->locale, $this->alt, $this->caption),
            $this->crop,
        );
    }
}

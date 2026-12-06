<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaText;

final readonly class MediaTextInput
{
    public function __construct(
        public string $locale,
        public ?string $alt = null,
        public ?string $caption = null,
        public ?string $credit = null,
    ) {}

    public function value(): MediaText
    {
        return new MediaText($this->locale, $this->alt, $this->caption, $this->credit);
    }
}

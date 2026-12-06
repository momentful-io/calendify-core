<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

final readonly class MediaRemoveUseInput
{
    public function __construct(public string $slot, public string $locale) {}
}

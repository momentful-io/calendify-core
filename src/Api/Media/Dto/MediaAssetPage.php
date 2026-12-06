<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authorized media-asset operation results and their bounded continuation. */
final readonly class MediaAssetPage
{
    /** @param list<MediaAsset> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

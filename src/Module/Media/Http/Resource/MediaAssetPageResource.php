<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaAssetPage;

final readonly class MediaAssetPageResource
{
    /** @param list<MediaAssetResource> $items */
    public function __construct(public array $items, public ?string $next) {}

    public static function from(MediaAssetPage $page): self
    {
        return new self(
            array_map(MediaAssetResource::from(...), $page->items),
            null === $page->next ? null : (string) $page->next,
        );
    }
}

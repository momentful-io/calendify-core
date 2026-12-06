<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaChoice;
use Calendify\Core\Api\Media\Dto\MediaChoicePage;

final readonly class MediaChoicePageResource
{
    /** @param list<array{id:string,version:string,state:string,mime:string,width:int,height:int,previewAvailable:bool}> $items */
    public function __construct(public array $items, public ?string $next) {}

    public static function from(MediaChoicePage $page): self
    {
        return new self(array_map(static fn(MediaChoice $item): array => [
            'id' => (string) $item->id,
            'version' => $item->version,
            'state' => $item->state,
            'mime' => $item->mime,
            'width' => $item->width,
            'height' => $item->height,
            'previewAvailable' => $item->previewAvailable,
        ], $page->items), null === $page->next ? null : (string) $page->next);
    }
}

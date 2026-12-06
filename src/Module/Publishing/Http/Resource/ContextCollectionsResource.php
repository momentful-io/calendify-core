<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;
use Calendify\Core\Api\Publishing\Dto\ContextCollection;
use Calendify\Core\Api\Publishing\Dto\ContextCollectionPage;

final readonly class ContextCollectionsResource
{
    /** @param list<array<string,mixed>> $items */
    public function __construct(
        #[ApiProperty(identifier: true)] public string $id,
        public array $items,
        public ?string $nextAfter,
        public string $locale,
    ) {}

    public static function from(ContextCollectionPage $page): self
    {
        return new self((string) $page->id, array_map(static fn(ContextCollection $item): array
            => [
                'collection' => PublicationContextResource::link($item->collection),
                'context' => PublicationContextResource::link($item->context),
                'period' => $item->period,
            ], $page->items), null === $page->nextAfter ? null : (string) $page->nextAfter, $page->locale);
    }
}

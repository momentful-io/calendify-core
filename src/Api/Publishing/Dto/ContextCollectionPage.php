<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Distinct current context collections, authorized before visible page sizing; no hidden total. */
final readonly class ContextCollectionPage
{
    /** @param list<ContextCollection> $items */
    public function __construct(
        public Identity $id,
        public array $items,
        public ?Identity $nextAfter,
        public string $locale,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Value\Identity;

/** Parser context constructed from an authorized immutable registration, never document authority. */
final readonly class SourceScope
{
    public function __construct(
        public Identity $source,
        public Identity $publisher,
        public string $key,
        public string $format,
    ) {}
}

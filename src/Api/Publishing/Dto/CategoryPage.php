<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authorized category operation results with their bounded continuation. */
final readonly class CategoryPage
{
    /** @param list<Category> $items */
    public function __construct(
        public ?Identity $publisher,
        public array $items,
        public ?Identity $nextAfter,
        public bool $canManage,
    ) {}
}

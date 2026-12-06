<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authorized location operation results with their bounded continuation. */
final readonly class LocationPage
{
    /** @param list<Location> $items */
    public function __construct(
        public Identity $publisher,
        public array $items,
        public ?Identity $nextAfter,
        public bool $canManage,
    ) {}
}

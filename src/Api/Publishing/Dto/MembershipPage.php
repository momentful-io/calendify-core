<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** UUID-ordered direct placements. Read inventory and management inventory enforce their respective admission; unreadable relationships stay opaque. */
final readonly class MembershipPage
{
    /** @param list<MembershipItem> $items */
    public function __construct(
        public Identity $id,
        public string $version,
        public bool $previewAvailable,
        public array $items,
        public ?string $next,
    ) {}
}

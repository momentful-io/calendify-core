<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authorized person operation results with their bounded continuation. */
final readonly class PersonPage
{
    /** @param list<Person> $items
     * @param list<string> $roles target-specific role choices; empty on a standalone publisher catalogue
     */
    public function __construct(
        public Identity $publisher,
        public array $items,
        public ?Identity $nextAfter,
        public bool $canManage,
        public array $roles = [],
    ) {}
}

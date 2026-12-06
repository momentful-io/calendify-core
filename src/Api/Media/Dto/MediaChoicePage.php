<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use Calendify\Core\Api\Value\Identity;

/** Admitted reusable media choices and their continuation for an editing operation. */
final readonly class MediaChoicePage
{
    /** @param list<MediaChoice> $items */
    public function __construct(public array $items, public ?Identity $next) {}
}

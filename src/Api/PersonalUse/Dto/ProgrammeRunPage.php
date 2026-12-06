<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current owner's active programme-start results and their continuation. */
final readonly class ProgrammeRunPage
{
    /** @param list<ProgrammeRun> $items */
    public function __construct(public array $items, public ?Identity $nextAfter) {}
}

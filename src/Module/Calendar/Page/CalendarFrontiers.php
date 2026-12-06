<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use SplMinHeap;

/**
 * Heap comparisons retain complete ordering of the admitted candidates.
 *
 * @extends SplMinHeap<array{array{0:int,1:int,2:string,3?:string}, int}>
 *
 * @internal
 */
final class CalendarFrontiers extends SplMinHeap
{
    public function __construct() {}

    protected function compare(mixed $value1, mixed $value2): int
    {
        return parent::compare($value1, $value2);
    }
}

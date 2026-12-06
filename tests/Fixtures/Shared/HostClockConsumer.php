<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Psr\Clock\ClockInterface;

/** An unrelated host service must retain the clock chosen by FrameworkBundle. */
final readonly class HostClockConsumer
{
    public function __construct(public ClockInterface $clock) {}
}

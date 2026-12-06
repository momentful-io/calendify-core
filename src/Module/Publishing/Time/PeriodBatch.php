<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

/** Only the active outer atomic import owns this set; nested writers share it.
 * The outer batch clears it in finally before publishing derived periods.
 *
 * @internal
 */
final class PeriodBatch
{
    /** @var array<string,true>|null */
    public ?array $pending = null;
}

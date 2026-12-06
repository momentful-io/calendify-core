<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

/** Optional conservative source filter; false may exclude only provably irrelevant authored rows. @internal */
interface RelativeRuleWindow
{
    /** @param array<string,mixed> $row */
    public function includes(array $row): bool;
}

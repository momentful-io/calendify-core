<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

/** Optional preparation capability for time-provider contract version 0.1. Existing \Calendify\Core\Extension\Contract\Time\TimeRuleProvider implementations retain their fallback. */
interface PreparedTimeRuleProvider extends TimeRuleProvider
{
    public function prepare(RuleInput $definition): PreparedTimeRule;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Extension\Contract\Time\RuleEvaluation;
use Calendify\Core\Extension\Contract\Time\RuleInput;
use Calendify\Core\Extension\Contract\Time\TimeRuleProvider;

/** Existing provider fallback: calls the actual provider for every run/context and original lookup.
 * @internal
 */
final readonly class ProviderRulePlan implements PreparedTimeRule
{
    public function __construct(private TimeRuleProvider $provider, private RuleInput $definition) {}

    public function evaluate(?RuleAnchor $anchor, ReadWindow $window): RuleEvaluation
    {
        return $this->provider->evaluate($this->definition->anchored($anchor), $window);
    }

    public function original(?RuleAnchor $anchor, string $originalKey): ?OccurrenceTime
    {
        return $this->provider->original($this->definition->anchored($anchor), $originalKey);
    }
}

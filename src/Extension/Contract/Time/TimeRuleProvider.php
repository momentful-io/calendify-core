<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;

/** Pure trusted code: no persistence/network. Core applies common authored exceptions. */
interface TimeRuleProvider
{
    public function describe(): RuleProviderDefinition;

    /** @return iterable<string> Installed local schemas */
    public function schemas(): iterable;

    /** @return array<array-key, string|int|bool|null> Must be a list; independent of database JSON formatting */
    public function temporalInputs(RuleInput $rule): array;

    public function evaluate(RuleInput $rule, ReadWindow $window): RuleEvaluation;

    /** Resolve a moved/excluded original even when it starts outside the query window. */
    public function original(RuleInput $rule, string $originalKey): ?OccurrenceTime;
}

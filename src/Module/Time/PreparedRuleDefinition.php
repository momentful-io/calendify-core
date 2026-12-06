<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Temporal\Value\Definition\OccurrenceException;
use Calendify\Core\Extension\Contract\Time\PreparedTimeRule;
use Calendify\Core\Extension\Contract\Time\RuleInput;

/** Request-local validated definition. Semantic guards are empty when no consumer needs them.
 * @internal
 */
final readonly class PreparedRuleDefinition
{
    /** @param list<OccurrenceException> $exceptions */
    public function __construct(
        public RuleInput $rule,
        public array $exceptions,
        public string $fingerprint,
        public string $sourceGuard,
        public PreparedTimeRule $prepared,
    ) {}
}

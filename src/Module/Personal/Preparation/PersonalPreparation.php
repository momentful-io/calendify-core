<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Preparation;

use Calendify\Core\Module\Personal\Read\PersonalIgnoreSet;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;

/** One current admission result, distinct from persistent preparation or authorization.
 * @internal
 */
final readonly class PersonalPreparation
{
    /** @param list<string> $roots
     * @param list<string> $runs
     * @param list<string> $contents
     * @param array<string,array<string,mixed>> $sourceBounds
     * @param array<string,array<string,mixed>> $missing
     */
    public function __construct(
        public PersonalReadPlan $plan,
        public array $roots,
        public array $runs,
        public array $contents,
        public PersonalIgnoreSet $positive,
        public array $missing,
        public bool $selections,
        public bool $unitFacts,
        public array $sourceBounds,
    ) {}
}

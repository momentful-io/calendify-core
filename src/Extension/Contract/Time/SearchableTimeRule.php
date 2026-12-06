<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use DateTimeImmutable;

/** Optional prepared-rule existence-search capability, independent of any content type or UI. */
interface SearchableTimeRule extends PreparedTimeRule
{
    /** All original slots starting strictly before their domain's exclusive upper bound.
     * Null means no upper criterion within Core's supported time domain, not a chosen search horizon.
     * Exhaustion must be complete; unsupported/incomplete work must throw. Each iterator step is
     * charged, including skipped candidates. Callers may stop after a validated positive witness.
     *
     * @return iterable<OccurrenceSlot>
     */
    public function originalsBefore(?RuleAnchor $anchor, ?CivilDate $dateUntil, ?DateTimeImmutable $utcUntil): iterable;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;

/** Full tuple/content/time checks after hash matching; distinct runs/placements remain distinct.
 * @internal
 */
final class OccurrenceSet
{
    /** @var array<string, TemporalOccurrence> */
    private array $rows = [];

    /** @param iterable<TemporalOccurrence> $occurrences */
    public function add(iterable $occurrences): void
    {
        foreach ($occurrences as $occurrence) {
            $target = $occurrence->target;
            $key = bin2hex($target->digest());
            $previous = $this->rows[$key] ?? null;
            if (null !== $previous && !$previous->target->sameAs($target)) {
                throw new OperationFailed('selection.hash_collision');
            }
            if (null !== $previous && $previous->time->columns() !== $occurrence->time->columns()) {
                throw new OperationFailed('reader.conflicting_occurrence');
            }
            $this->rows[$key] = $occurrence;
        }
    }

    /** @return list<TemporalOccurrence> */
    public function values(): array
    {
        return array_values($this->rows);
    }
}

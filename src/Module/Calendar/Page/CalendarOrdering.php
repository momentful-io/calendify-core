<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Page;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Shared\Paging\OccurrenceContinuation;
use Calendify\Core\Shared\Paging\OccurrenceOrderKey;
use Calendify\Core\Shared\Time\ViewerOrder;

/** Select the exact ranked/time/identity prefix using the existing bounded candidate heap.
 * @internal
 */
final class CalendarOrdering
{
    /**
     * @param list<TemporalOccurrence> $occurrences Complete authorized finite-window result
     * @param array<string,int|string> $ranks Current logical occurrence digest → nonnegative rank
     *
     * @return array{list<TemporalOccurrence>, ?OccurrenceOrderKey} Page and last position if more results remain
     */
    public function page(
        array $occurrences,
        ViewerWindow $window,
        ?OccurrenceContinuation $continuation,
        int $size,
        array $ranks = [],
        bool $retainExtra = false,
    ): array {
        $order = new ViewerOrder($window->zone);
        $selection = new CalendarPageSelection($size);
        $identities = [];
        foreach ($occurrences as $occurrence) {
            if (!$window->contains($occurrence->time)) {
                continue;
            }
            $key = OccurrenceOrderKey::create($occurrence->time, $occurrence->target, $order);
            if ([] !== $ranks) {
                $key = $key->withRank($ranks[bin2hex($occurrence->target->digest())] ?? 0);
            }
            $digest = $key->key();
            if (isset($identities[$digest]) && !$identities[$digest]->sameAs($occurrence->target)) {
                throw new OperationFailed('selection.hash_collision');
            }
            $identities[$digest] = $occurrence->target;
            if (null === $continuation || $key->compare($continuation->after) > 0) {
                $selection->offer([[$key, $occurrence]]);
            }
        }

        return $selection->finish($retainExtra);
    }
}

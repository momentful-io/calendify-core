<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Publishing\Time\RelativeRuleWindow;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Module\Time\ZonedRelativeWindow;

/** Request-local scalar bounds over current authorized run paths; no temporal or authorization cache.
 * @internal
 */
final readonly class PersonalRelativeWindow implements RelativeRuleWindow
{
    /** @var array<string, array<string, array{int,int,int,int,string}>> Content -> offset windows/max/min valid date/zone */
    private array $windows;
    private ZonedRelativeWindow $zoned;
    /** @var array<string, true> Paths whose seconds require canonical rejection/evaluation */
    private array $canonical;

    /** @param array<string,true> $providers Explicitly installed shared-layout capabilities */
    public function __construct(PersonalReadPlan $plan, ReadWindow $window, private array $providers)
    {
        $windows = $canonical = [];
        $this->zoned = new ZonedRelativeWindow($window);
        $last = CivilDate::fromString('9999-12-31');
        $first = CivilDate::fromString('1000-01-01');
        foreach ($plan->runs as $run) {
            $from = $run->anchor->daysUntil($window->dateFrom);
            $until = $run->anchor->daysUntil($window->dateUntil);
            $maximum = $run->anchor->daysUntil($last);
            $minimum = $run->anchor->daysUntil($first);
            foreach ($plan->graphs['p' . $run->collectionKey] as $leaf) {
                $key = 'p' . $leaf['id'];
                $days = (int) $leaf['composed_days'];
                if (0 !== (int) $leaf['composed_seconds']) {
                    $canonical[$key] = true;
                }
                $bounds = [$from - $days, $until - $days, $maximum - $days, $minimum - $days, $run->timezone];
                $signature = implode(':', $bounds);
                if (!isset($windows[$key][$signature])) {
                    $windows[$key][$signature] = $bounds;
                }
            }
        }
        $this->windows = $windows;
        $this->canonical = $canonical;
    }

    public static function forRead(PersonalReadPlan $plan, ?ReadWindow $window, SeriesEvaluator $evaluator): ?self
    {
        $policy = $plan->context->policies;
        if ([] === $plan->runs || null === $window || null === $policy
            || FreshnessPolicy::ControlledWrites !== $policy->freshness
            || $policy->checks->source()
            || $plan->context->capturesSource()) {
            return null;
        }
        $providers = $evaluator->relativeUnitReaders();

        return [] === $providers ? null : new self($plan, $window, $providers);
    }

    /** @param array<string,mixed> $row Size-admitted scalar source metadata, never a payload */
    public function includes(array $row): bool
    {
        $key = 'p' . $row['content_id'];
        if ($this->needsCanonical($row, $key)) {
            return true;
        }
        if ('zoned' === $row['relative_shape']) {
            return $this->zoned->includes($row, $this->windows[$key]);
        }
        $range = $this->range($row);
        if (null === $range) {
            return true;
        }
        foreach ($this->windows[$key] as $bounds) {
            if ($this->possible($bounds, $range[0], $range[1])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $row */
    private function needsCanonical(array $row, string $key): bool
    {
        return !isset($this->providers[(string) $row['provider_key']], $this->windows[$key])
            || isset($this->canonical[$key])
            || !(bool) $row['relative_supported']
            || (bool) $row['relative_has_overrides'];
    }

    /** @param array<string,mixed> $row
     * @return array{int,?int}|null
     */
    private function range(array $row): ?array
    {
        $shape = $row['relative_shape'];
        $duration = $row['relative_duration_type'];
        if (!\in_array($shape, ['date', 'unknown'], true) || !\in_array($duration, ['INTEGER', 'NULL'], true)
            || ('date' === $shape && 'NULL' === $duration)
            || null === $row['offset_days']) {
            return null;
        }
        $offset = (int) $row['offset_days'];
        $days = 'NULL' === $duration ? null : (int) $row['relative_duration_days'];

        return $this->validRange($offset, $days) ? [$offset, $days] : null;
    }

    private function validRange(int $offset, ?int $days): bool
    {
        return $offset >= 0 && $offset <= 2147483647 && (null === $days || ($days >= 1 && $days <= 2147483647));
    }

    /** @param array{int,int,int,int,string} $bounds */
    private function possible(array $bounds, int $offset, ?int $days): bool
    {
        [$from, $until, $maximum] = $bounds;
        // Preserve canonical SQL-range errors even outside the requested window.
        if ($offset > $maximum || (null !== $days && $offset + $days > $maximum)) {
            return true;
        }

        return $offset < $until && (null === $days ? $offset >= $from : $offset + $days > $from);
    }
}

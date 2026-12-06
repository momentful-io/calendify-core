<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Fixed;

use Calendify\Core\Api\Temporal\Value\Freshness\FreshnessPolicy;
use Calendify\Core\Api\Temporal\Value\Paging\PaginationPolicy;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Persistence\RelativeMembershipQuery;
use Calendify\Core\Module\Calendar\Source\CalendarReadContext;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Time\ZonedRelativeWindow as PersonalZonedWindow;

/** Conservative direct-leaf selection before graph hydration, never a final page.
 * @internal
 */
final readonly class RelativeMembershipCandidates
{
    /** @param list<string> $providers
     * @param list<array{string,string,string}> $zones
     */
    private function __construct(
        private string $account,
        private ReadWindow $window,
        private array $providers,
        private array $zones,
    ) {}

    /** @param list<PersonalRunSource> $runs
     * @param array<string,true> $providers installed version1 unit capabilities, not supplied SQL
     */
    public static function forRead(
        string $account,
        array $runs,
        CalendarReadContext $context,
        ?ReadWindow $window,
        array $providers,
    ): ?self {
        $policy = $context->policies;
        if (null === $window || [] === $runs || [] === $providers || null === $policy
            || FreshnessPolicy::ControlledWrites !== $policy->freshness
            || $policy->checks->source()
            || PaginationPolicy::LiveKeyset !== $policy->pagination) {
            return null;
        }

        return new self($account, $window, array_keys($providers), self::zoneBounds($runs, $window));
    }

    /** @param list<PersonalRunSource> $runs
     * @return list<array{string,string,string}>
     */
    private static function zoneBounds(array $runs, ReadWindow $window): array
    {
        $zones = [];
        foreach ($runs as $run) {
            $zones[$run->timezone] = true;
        }
        $bounds = [];
        if (\count($zones) <= 8) {
            $zoned = new PersonalZonedWindow($window);
            foreach (array_keys($zones) as $zone) {
                $range = $zoned->sqlDayBounds($zone);
                if (null === $range) {
                    $bounds = [];
                    break;
                }
                $bounds[] = [$zone, ...$range];
            }
        }

        return $bounds;
    }

    public function query(): RelativeMembershipQuery
    {
        return new RelativeMembershipQuery($this->account, $this->window, $this->providers, $this->zones);
    }
}

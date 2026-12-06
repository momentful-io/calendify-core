<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Source;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Publishing\Time\PeriodReadAdmission;

/** Calendar preparation admission for maintained authored-period metadata. @internal */
final readonly class CollectionPeriodAdmission implements PeriodReadAdmission
{
    public function __construct(private ReadFreshness $freshness, private FreshnessQueries $queries) {}

    public function sourceChecksRequired(string $collection, ?ReadPolicy $policy = null): bool
    {
        $state = $this->freshness->acquire($policy);
        $this->assertAvailable($collection);

        return $state->checks->source();
    }

    public function assertAvailable(string $collection): void
    {
        CalendarPreparationScope::maintenance($collection, $this->queries);
    }
}

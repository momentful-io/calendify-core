<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\RunOccurrencesInterface;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Source\CalendarReadSnapshot;
use Calendify\Core\Module\Personal\Evaluation\RunEvaluation;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Closure;

/** Actual owned-run temporal consumer; authoritative comparison, no global derived coverage promise.
 * @internal
 */
final readonly class RunOccurrences implements RunOccurrencesInterface
{
    public function __construct(
        private RunEvaluation $evaluation,
        private PersonalDiscovery $personalDiscovery,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @return list<TemporalOccurrence> */
    public function read(AuthenticatedAccount $actor, ReadWindow $window): array
    {
        return $this->consume(
            $actor,
            $window,
            static fn(CalendarReadSnapshot $snapshot): array => $snapshot->occurrences,
        );
    }

    /**
     * @param Closure(CalendarReadSnapshot): T $consume
     *
     * @return T
     * @internal Core-only continuation remains inside the operation-local source read; no calendar header is fabricated
     *
     * @template T
     *
     */
    public function consume(AuthenticatedAccount $actor, ReadWindow $window, Closure $consume): mixed
    {
        $window = new ReadWindow(
            $window->dateFrom,
            $window->dateUntil,
            $window->utcFrom,
            $window->utcUntil,
            $this->readLimits->maxWindowDays,
        );

        return $this->personalDiscovery->consume($actor, function (PersonalReadPlan $plan) use ($window, $consume) {
            $output = $this->evaluation->evaluate($plan, $window);

            return $consume(new CalendarReadSnapshot($output, $plan->context, $plan->connection));
        });
    }
}

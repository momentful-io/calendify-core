<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Persistence\UnitPreparationQueries;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Time\TimeDataVersion;

/** Controlled-write personal admission when root ordering metadata is unavailable.
 * Existing generations prove complete time units, never access. Complex sources
 * and unavailable units retain canonical evaluation; ordinary reads publish nothing.
 *
 * @internal
 */
final readonly class UnitAvailability
{
    public function __construct(
        private RuleRegistry $providers,
        private UnitPreparationQueries $unitPreparationQueries,
    ) {}

    /** The caller already admitted current owner reasons/root authority and on_write/live mode.
     * @param list<string> $roots
     *
     * @return array<string,array{relative:bool,runs_ready:bool,providers:list<string>,unit_facts:bool}>
     */
    public function available(array $roots, ReadWindow $window): array
    {
        if ([] === $roots) {
            return [];
        }
        $queries = $this->unitPreparationQueries;
        if (!$queries->hasFacts()) {
            return [];
        }
        $simple = array_values(array_diff($roots, $queries->complexRoots($roots)));
        if ([] === $simple) {
            return [];
        }
        $identity = $this->providers->preparationIdentity((new TimeDataVersion())->current());
        $ready = array_diff($simple, $queries->missingSeries($simple, $window, $identity));
        $missingRuns = array_fill_keys($queries->missingRuns($simple, $window, $identity), true);
        $providerKeys = array_keys($this->providers->preparationVersions());
        $result = [];
        foreach ($ready as $root) {
            $result[$root] = [
                'relative' => false,
                'runs_ready' => !isset($missingRuns[$root]),
                'providers' => $providerKeys,
                'unit_facts' => true,
            ];
        }

        return $result;
    }
}

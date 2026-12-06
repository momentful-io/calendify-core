<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Evaluation;

use Calendify\Core\Api\Temporal\Dto\TemporalOccurrence;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Personal\Read\PersonalDefinitionCapture;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\RelativeUnitMemo;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Generator;

/** Authoritative shared definitions, resolved per distinct active run/path under original scopes.
 * @internal
 */
final readonly class RunEvaluation
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private RuleRegistry $providers,
        private TypeRegistry $types,
        private InstallationGuard $installationGuard,
        private RuleQueries $ruleQueries,
    ) {}

    /** @return list<TemporalOccurrence> */
    public function evaluate(PersonalReadPlan $plan, ReadWindow $window): array
    {
        $evaluator = $this->seriesEvaluator;
        $capture = new PersonalDefinitionCapture(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $evaluator,
            types: $this->types,
            installationGuard: $this->installationGuard,
            ruleQueries: $this->ruleQueries,
        );
        [$definitions, $roots, $timeVersion] = $capture->capture($plan, window: $window);
        $output = $this->evaluateCaptured($plan, $definitions, $roots, $window);
        $capture->finish($timeVersion);

        return $output;
    }

    /**
     * @param array<string, list<PreparedRuleDefinition>> $definitions
     * @param array<string, string> $roots
     *
     * @return list<TemporalOccurrence>
     * @internal definitions/root digests must come from current PersonalDefinitionCapture during this operation-local source read
     *
     */
    public function evaluateCaptured(
        PersonalReadPlan $plan,
        array $definitions,
        array $roots,
        ReadWindow $window,
        ?RelativeUnitMemo $memo = null,
    ): array {
        return iterator_to_array($this->iterateCaptured($plan, $definitions, $roots, $window, $memo, false), false);
    }

    /** @param array<string,list<PreparedRuleDefinition>> $definitions
     * @param array<string,string> $roots
     *
     * @return Generator<int,TemporalOccurrence>
     */
    public function iterateCaptured(
        PersonalReadPlan $plan,
        array $definitions,
        array $roots,
        ReadWindow $window,
        ?RelativeUnitMemo $memo = null,
        bool $stream = true,
    ): Generator {
        $evaluator = $this->seriesEvaluator;
        $unit = new RunUnitEvaluation(
            $evaluator,
            $stream
                ? null
                : ($memo ?? new RelativeUnitMemo(
                    $evaluator, $this->providers->relativeUnitReaders(), $window,
                )),
        );
        foreach ($plan->runs as $run) {
            $root = 'p' . $run->collectionKey;
            if ($plan->context->capturesSource()) {
                $encoded = json_encode([
                    'run-authoritative/1',
                    (string) $run->id,
                    (string) $run->collection,
                    (string) $run->anchor,
                    $run->timezone,
                    bin2hex($roots[$root]),
                ], \JSON_THROW_ON_ERROR);
                $fingerprint = hash('sha256', $encoded, true);
                $plan->context->append('run-output', [(string) $run->id, bin2hex($fingerprint)]);
            }
            yield from $unit->iterate($run, $plan->graphs[$root], $definitions, $plan->ignores, $window, $stream);
        }
    }
}

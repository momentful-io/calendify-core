<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Read;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Personal\Source\PersonalReadPlan;
use Calendify\Core\Module\Personal\Source\PersonalRunSource;
use Calendify\Core\Module\Publishing\Persistence\RuleQueries;
use Calendify\Core\Module\Publishing\Time\AuthoredRuleDefinitions;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;

/** Capture complete current definitions for authoritative comparison, independently of derived run completeness.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class PersonalDefinitionCapture
{
    public function __construct(
        private SeriesDefinitions $seriesDefinitions,
        private SeriesEvaluator $evaluator,
        private TypeRegistry $types,
        private InstallationGuard $installationGuard,
        private RuleQueries $ruleQueries,
    ) {}

    /** @return array{array<string, list<PreparedRuleDefinition>>, array<string, string>, string, PersonalRuleScope} */
    public function capture(
        PersonalReadPlan $plan,
        bool $includePublic = false,
        ?PersonalFixedSelection $shared = null,
        ?ReadWindow $window = null,
    ): array {
        $timeVersion = $this->installationGuard->checkTemporal();
        [$owners, $roots] = $this->owners($plan);
        $scope = new PersonalRuleScope($plan, $owners, $includePublic);
        $rules = [];
        $capture = new AuthoredRuleDefinitions(
            seriesDefinitions: $this->seriesDefinitions,
            evaluator: $this->evaluator,
            ruleQueries: $this->ruleQueries,
            temporalOnly: !($plan->context->policies?->checks->source() ?? true),
        );
        $relative = PersonalRelativeWindow::forRead($plan, $window, $this->evaluator);
        $requiredOwners = array_filter($scope->owners, static fn(string $key): bool => null === $shared
            || !isset($shared->contents[$key])
            || isset($owners[$key]), \ARRAY_FILTER_USE_KEY);
        foreach (array_chunk(array_values($requiredOwners), 500) as $batch) {
            foreach (
                $capture->capture(
                    $batch,
                    $timeVersion,
                    $scope->requires(...),
                    $plan->context->capturesSource(),
                    $plan->context->streamProfile,
                    $relative,
                ) as $key => $definitions
            ) {
                $rules[$key] = $definitions;
                if ($plan->context->capturesSource()) {
                    foreach ($definitions as $definition) {
                        $plan->context->append('authored-rule', [
                            (string) $definition->rule->content,
                            (string) $definition->rule->series,
                            bin2hex($definition->fingerprint),
                            bin2hex($definition->sourceGuard),
                        ]);
                    }
                }
            }
        }
        $digests = [];
        foreach (array_keys($roots) as $key) {
            $digests[$key] = $plan->context->capturesSource() ? $this->digest($plan, $key, $rules, $timeVersion) : '';
        }

        return [$rules, $digests, $timeVersion, $scope];
    }

    /** @return array{array<string, array<string, mixed>>, array<string, PersonalRunSource>} */
    private function owners(PersonalReadPlan $plan): array
    {
        $owners = [];
        $roots = [];
        foreach ($plan->runs as $run) {
            $roots['p' . $run->collectionKey] = $run;
        }
        foreach ($roots as $key => $run) {
            $metadata = $plan->context->metadata($run->collection);
            $type = $this->types->definition((string) $metadata['type_key']);
            if (!$type->personallyStartable) {
                throw new OperationFailed(
                    'time.run_capability_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'capability.unavailable',
                );
            }
            if ($plan->context->capturesSource()) {
                $plan->context->append(
                    'run-type',
                    [
                        (string) $run->collection,
                        $type->key,
                        $type->payloadSchema,
                        $type->contractVersion,
                        $type->personallyStartable,
                    ],
                );
            }
            foreach ($plan->graphs[$key] as $leaf) {
                if ((null === $plan->context->streamProfile
                        || $plan->context->streamProfile->content(
                            (string) $leaf['type_key'],
                        ))
                    && !$plan->ignores->publication(Identity::fromBytes((string) $leaf['public_uuid']))) {
                    $owners['p' . $leaf['id']] = $leaf;
                }
            }
        }

        return [$owners, $roots];
    }

    /** @param array<string, list<PreparedRuleDefinition>> $rules */
    private function digest(PersonalReadPlan $plan, string $root, array $rules, string $timeVersion): string
    {
        $fingerprints = [];
        foreach ($plan->graphs[$root] as $leaf) {
            foreach ($rules['p' . $leaf['id']] ?? [] as $definition) {
                $fingerprints[(string) $definition->rule->series] = bin2hex($definition->fingerprint);
            }
        }
        uksort($fingerprints, static function (string $a, string $b): int {
            return strcmp($a, $b);
        });
        $encoded = json_encode(
            ['shared-run-definition/1', $timeVersion, bin2hex($plan->graphTimeDigests[$root]), $fingerprints],
            \JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $encoded, true);
    }

    public function finish(string $timeVersion): void
    {
        if ($timeVersion !== $this->installationGuard->checkTemporal()) {
            throw new OperationFailed('time.data_changed_during_resolution');
        }
    }
}

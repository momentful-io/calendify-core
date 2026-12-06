<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\PersonalUse\Value\PlacementPath;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Time\RuleAnchor;
use Calendify\Core\Module\Calendar\Persistence\CacheQueries;
use Calendify\Core\Module\Calendar\Persistence\RunCacheQueries;
use Calendify\Core\Module\Publishing\Time\RuleOverrides;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\PreparedRuleDefinition;
use Calendify\Core\Module\Time\RelativeUnitMemo;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Shared\Time\TimeDataVersion;
use DateTimeImmutable;
use DateTimeZone;

/** A producer for the existing run-unit schema. Time evaluation remains the canonical provider pipeline.
 * Run/anchor/path identities, canonical provider evaluation and existing cache rows compose the run-unit producer.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class RunOccurrencePreparation
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private RuleRegistry $providers,
        private RunCacheQueries $runCacheQueries,
        private CacheQueries $cacheQueries,
        private RuleOverrides $ruleOverrides,
    ) {}

    /** Advance at most one unavailable immutable run unit. Existing complete units
     * are retained; supported deltas keep them current while a root is building.
     *
     * @param list<string> $providerKeys
     */
    public function ensure(string $root, ReadWindow $window, array $providerKeys): bool
    {
        $queries = $this->runCacheQueries;
        $runs = $queries->runs($root);
        if ([] === $runs) {
            return true;
        }
        $ids = array_map(strval(...), array_column($runs, 'id'));
        $coverage = $queries->coverage($ids);
        $counts = $queries->rowCounts($ids);
        $rebuilt = false;
        foreach ($runs as $run) {
            $id = (string) $run['id'];
            if ($this->consistent([$run], $coverage, $window, $providerKeys)
                && ($counts[$id] ?? -1) === (int) $coverage[$id]['expected_row_count']) {
                continue;
            }
            if ($rebuilt) {
                return false;
            }
            $this->rebuild($root, $window, providerKeys: $providerKeys, onlyRun: $id);
            $rebuilt = true;
        }

        return true;
    }

    /** @param list<array<string,mixed>> $runs
     * @param array<string,array<string,mixed>> $coverage
     * @param list<string> $providerKeys
     */
    private function consistent(array $runs, array $coverage, ReadWindow $window, array $providerKeys): bool
    {
        foreach ($runs as $run) {
            if (!isset($coverage[(string) $run['id']])
                || ($coverage[(string) $run['id']]['preparation_identity'] ?? null)
                !== $this->providers->preparationIdentity((new TimeDataVersion())->current())
                || !hash_equals(
                    $this->fingerprint($run, $window, $providerKeys),
                    (string) $coverage[(string) $run['id']]['fingerprint'],
                )) {
                return false;
            }
        }

        return true;
    }

    /** The run-unit fingerprint binds immutable anchor, environment and finite window.
     * Mutable content/rule inputs use transactional readiness and current candidate guards;
     * series-unit fingerprints retain their canonical definition semantics.
     *
     * @param array<string,mixed> $run
     * @param list<string> $providerKeys
     */
    private function fingerprint(array $run, ReadWindow $window, array $providerKeys): string
    {
        return hash('sha256', serialize([
            'run-anchor-window/1',
            $run['public_uuid'],
            $run['anchor_date'],
            $run['timezone'],
            (new TimeDataVersion())->current(),
            array_intersect_key($this->providers->preparationVersions(), array_fill_keys($providerKeys, true)),
            (string) $window->dateFrom,
            (string) $window->dateUntil,
            $window->utcFrom->format('Y-m-d H:i:s.u'),
            $window->utcUntil->format('Y-m-d H:i:s.u'),
        ]), true);
    }

    /** @param list<string>|null $contents Null rebuilds the complete run units
     * @param list<string> $providerKeys
     */
    public function rebuild(
        string $root,
        ReadWindow $window,
        ?array $contents = null,
        array $providerKeys = [],
        ?string $onlyRun = null,
        bool $availableOnly = false,
    ): int {
        $queries = $this->runCacheQueries;
        $runs = $queries->runs($root, $onlyRun);
        if ([] === $runs) {
            return 0;
        }
        $runIds = array_map(strval(...), array_column($runs, 'id'));
        $coverage = null === $contents ? [] : $queries->coverage($runIds);
        if (null !== $contents) {
            $runs = $this->retainedRuns($runs, $coverage, $window, $providerKeys, $availableOnly);
        }
        if (null === $runs) {
            return -1;
        }
        if ([] === $runs) {
            return 0;
        }
        $runIds = array_map(strval(...), array_column($runs, 'id'));
        $queries->clear($runIds, $contents);
        $generations = $fingerprints = [];
        foreach ($runs as $run) {
            $key = (string) $run['id'];
            $generations[$key] = null === $contents ? Identity::create()->bytes()
                : (string) $coverage[$key]['generation_token'];
            $fingerprints[$key] = $this->fingerprint($run, $window, $providerKeys);
        }
        $counts = $this->writeRows($root, $runs, $window, $contents, $generations, $fingerprints);
        if (null !== $contents) {
            $queries->completeCounts($runIds);

            return array_sum($counts);
        }
        $this->publish($runs, $window, $generations, $fingerprints, $counts);

        return array_sum($counts);
    }

    /** @param list<array<string,mixed>> $runs
     * @param array<string,array<string,mixed>> $coverage
     * @param list<string> $providerKeys
     *
     * @return list<array<string,mixed>>|null
     */
    private function retainedRuns(
        array $runs,
        array $coverage,
        ReadWindow $window,
        array $providerKeys,
        bool $availableOnly,
    ): ?array {
        if ($this->consistent($runs, $coverage, $window, $providerKeys)) {
            return $runs;
        }
        if (!$availableOnly) {
            return null;
        }

        return array_values(
            array_filter($runs, fn(array $run): bool => $this->consistent([$run], $coverage, $window, $providerKeys)),
        );
    }

    /** @param list<array<string,mixed>> $runs
     * @param list<string>|null $contents
     * @param array<string,string> $generations
     * @param array<string,string> $fingerprints
     *
     * @return array<string,int>
     */
    private function writeRows(
        string $root,
        array $runs,
        ReadWindow $window,
        ?array $contents,
        array $generations,
        array $fingerprints,
    ): array {
        $queries = $this->runCacheQueries;
        $counts = array_fill_keys(array_map(strval(...), array_column($runs, 'id')), 0);
        $evaluator = $this->seriesEvaluator;
        $normalizer = $this->seriesDefinitions;
        $memo = new RelativeUnitMemo($evaluator, $this->providers->relativeUnitReaders(), $window);
        $storage = $this->cacheQueries;
        $pending = [];
        $after = null;
        do {
            $rows = $queries->rules($root, $after, $contents);
            $patches = $this->ruleOverrides->load($rows);
            foreach ($rows as $row) {
                $after = [(string) $row['membership_id'], (string) $row['id']];
                $content = Identity::fromBytes((string) $row['content_uuid']);
                $series = Identity::fromBytes((string) $row['public_uuid']);
                $rule = $normalizer->ruleInput($content, $series, $row);
                [$exceptions] = $normalizer->normalizeExceptions($patches['r' . $row['id']] ?? []);
                $fingerprint = $evaluator->fingerprint($rule, $exceptions, (new TimeDataVersion())->current());
                $definition = new PreparedRuleDefinition(
                    $rule,
                    $exceptions,
                    $fingerprint,
                    '',
                    $evaluator->prepare($rule),
                );
                foreach ($runs as $run) {
                    $key = (string) $run['id'];
                    $path = PlacementPath::fromString((string) Identity::fromBytes((string) $row['membership_uuid']));
                    $anchor = $this->anchor($run, $row, $path, (string) $rule->fields['shape']);
                    foreach ($memo->evaluate($definition, $anchor) as $slot) {
                        $target = SelectionTarget::personal($content, $series, $slot->originalKey, $anchor->run, $path);
                        $pending[] = [
                            'occurrence_key' => $target->digest(),
                            'unit_kind' => 'run',
                            'unit_id' => $key,
                            'generation_token' => $generations[$key],
                            'content_id' => (string) $row['content_id'],
                            'series_id' => (string) $row['id'],
                            'run_id' => $key,
                            'original_key' => $slot->originalKey,
                            'placement_path' => (string) $path,
                            'fingerprint' => $fingerprints[$key],
                        ] + $slot->time->columns();
                        ++$counts[$key];
                        if (\count($pending) >= 500) {
                            $storage->insertRows(
                                'cache_occurrence',
                                $pending,
                                ['occurrence_key', 'generation_token', 'fingerprint'],
                            );
                            $pending = [];
                        }
                    }
                }
            }
        } while (500 === \count($rows));
        $storage->insertRows('cache_occurrence', $pending, ['occurrence_key', 'generation_token', 'fingerprint']);

        return $counts;
    }

    /** @param array<string,mixed> $run
     * @param array<string,mixed> $row
     */
    private function anchor(array $run, array $row, PlacementPath $path, string $shape): RuleAnchor
    {
        $anchor = new RuleAnchor(
            Identity::fromBytes((string) $run['public_uuid']),
            Identity::fromBytes((string) $run['collection_uuid']),
            CivilDate::fromString((string) $run['anchor_date']),
            (string) $run['timezone'],
            $path,
            (int) $row['placement_days'],
            (int) $row['placement_seconds'],
        );
        if ('relative' !== $shape && (0 !== $anchor->offsetDays || 0 !== $anchor->offsetSeconds)) {
            throw new OperationFailed(
                'time.fixed_anchor_offset_unsupported',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }

        return $anchor;
    }

    /** @param list<array<string,mixed>> $runs
     * @param array<string,string> $generations
     * @param array<string,string> $fingerprints
     * @param array<string,int> $counts
     */
    private function publish(
        array $runs,
        ReadWindow $window,
        array $generations,
        array $fingerprints,
        array $counts,
    ): void {
        $storage = $this->cacheQueries;
        foreach ($runs as $run) {
            $key = (string) $run['id'];
            $fingerprint = $fingerprints[$key];
            $storage->insertRows('cache_evaluation_coverage', [
                [
                    'unit_kind' => 'run',
                    'unit_id' => $key,
                    'generation_token' => $generations[$key],
                    'preparation_identity' => $this->providers->preparationIdentity((new TimeDataVersion())->current()),
                    'date_from' => (string) $window->dateFrom,
                    'date_until' => (string) $window->dateUntil,
                    'utc_from' => $window->utcFrom->format('Y-m-d H:i:s.u'),
                    'utc_until' => $window->utcUntil->format('Y-m-d H:i:s.u'),
                    'fingerprint' => $fingerprint,
                    'expected_row_count' => $counts[$key],
                    'completed_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
                ],
            ], ['generation_token', 'fingerprint', 'preparation_identity']);
        }
    }
}

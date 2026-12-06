<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Cache;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Operation\OperationScope;
use JsonException;

/** Supported writers publish readiness; ordinary reads do not enumerate or count source units.
 * @internal
 */
final readonly class CandidateCoverage
{
    public function __construct(
        private RuleRegistry $providers,
        private OperationScope $operationScope,
        private ClassificationCacheMode $classificationMode,
        private ReadFreshness $readFreshness,
        private CandidateOrderQueries $candidateOrderQueries,
    ) {}

    /** @param list<string> $roots
     * @return array<string,array<string,mixed>>|null null selects the complete canonical path
     */
    public function load(array $roots, ReadWindow $window): ?array
    {
        if (ClassificationCacheMode::OnWrite !== $this->classificationMode) {
            return null;
        }
        $result = $this->available($roots, $window);

        return \count($result) === \count(array_unique($roots)) ? $result : null;
    }

    /** Keep individually valid roots when another root needs authoritative evaluation.
     * @param list<string> $roots
     *
     * @return array<string,array<string,mixed>>
     */
    public function available(array $roots, ReadWindow $window): array
    {
        return $this->inspect($roots, $window)[0];
    }

    /** Classification survives loss of occurrence/order preparation and supplies independent maintained bounds.
     * @param list<string> $roots
     *
     * @return array{array<string,array<string,mixed>>,array<string,array<string,mixed>>}
     */
    public function inspect(array $roots, ReadWindow $window): array
    {
        if (ClassificationCacheMode::OnWrite !== $this->classificationMode) {
            return [[], []];
        }
        $environment = $this->readFreshness->environment($this->providers);
        $versions = $this->providers->preparationVersions();
        $result = $bounds = [];
        foreach (array_chunk(array_values(array_unique($roots)), 500) as $batch) {
            foreach (($this->candidateOrderQueries)->metadata($batch) as $row) {
                $document = $this->document($row);
                $bound = $this->bounds($row, $document);
                if (null !== $bound) {
                    $bounds[(string) $row['id']] = $bound;
                }
                $candidate = $this->current($row, $document, $window, $environment, $versions);
                if (null === $candidate) {
                    if (!$this->ineligible($row, $document, $environment, $versions)) {
                        $operation = $this->operationScope->current();
                        if (null !== $operation) {
                            $operation->candidateRecovery[(string) $row['id']] = $window;
                        }
                    }
                    continue;
                }
                $result[(string) $row['id']] = $candidate;
            }
        }

        return [$result, $bounds];
    }

    /** @param list<string> $keys */
    public function environment(array $keys): string
    {
        return $this->signature(
            $this->readFreshness->environment($this->providers),
            $this->providers->preparationVersions(),
            $keys,
        );
    }

    /** @param array<string,array{string,string,string,string}> $versions
     * @param list<string> $keys
     */
    private function signature(string $environment, array $versions, array $keys): string
    {
        return hash(
            'sha256',
            $environment . json_encode(
                array_intersect_key($versions, array_fill_keys($keys, true)),
                \JSON_THROW_ON_ERROR,
            ),
        );
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function document(array $row): array
    {
        try {
            $document = json_decode((string) ($row['metadata'] ?? '{}'), true, 16, \JSON_THROW_ON_ERROR);

            return \is_array($document) ? $document : [];
        } catch (JsonException) {
            return [];
        }
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $document
     *
     * @return array<string,mixed>|null
     */
    private function bounds(array $row, array $document): ?array
    {
        if (null === $row['metadata'] || (string) $row['source_revision'] !== (string) $row['read_revision']) {
            return null;
        }
        $bounds = $document['temporalBounds'] ?? null;
        if (!$this->validBounds($bounds) || !\is_bool($document['direct'] ?? null)) {
            return null;
        }

        return $bounds + ['revision' => (string) $row['read_revision'], 'direct' => $document['direct']];
    }

    /** @phpstan-assert-if-true array{native:bool,relative:bool,other:bool,recurrenceDays:?int} $bounds */
    private function validBounds(mixed $bounds): bool
    {
        return \is_array($bounds) && \is_bool($bounds['native'] ?? null) && \is_bool($bounds['relative'] ?? null)
            && \is_bool($bounds['other'] ?? null)
            && array_key_exists('recurrenceDays', $bounds)
            && $this->validDuration($bounds['recurrenceDays']);
    }

    /** @phpstan-assert-if-true int|null $days */
    private function validDuration(mixed $days): bool
    {
        return null === $days || (\is_int($days) && $days >= 0);
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $document
     * @param array<string,array{string,string,string,string}> $versions
     *
     * @return array<string,mixed>|null
     */
    private function current(
        array $row,
        array $document,
        ?ReadWindow $window,
        string $environment,
        array $versions,
    ): ?array {
        $candidate = $document['candidate'] ?? null;
        if (!\is_array($candidate) || true !== ($candidate['ready'] ?? false)
            || ($candidate['revision'] ?? null) !== (string) $row['read_revision']
            || !$this->validWindow($candidate, $window)) {
            return null;
        }
        $keys = $this->providerKeys($candidate['providers'] ?? null, $versions);
        if (null === $keys
            || ($candidate['environment'] ?? null) !== $this->signature(
                $environment,
                $versions,
                $keys,
            )) {
            return null;
        }

        return $candidate;
    }

    /** @param array<string,mixed> $candidate */
    private function validWindow(array $candidate, ?ReadWindow $window): bool
    {
        foreach (['date_from', 'date_until', 'utc_from', 'utc_until'] as $key) {
            if (!\is_string($candidate[$key] ?? null)) {
                return false;
            }
        }

        return $candidate['date_from'] < $candidate['date_until'] && $candidate['utc_from'] < $candidate['utc_until']
            && (null === $window || $this->contains($candidate, $window));
    }

    /** @param array<string,mixed> $value */
    private function contains(array $value, ReadWindow $window): bool
    {
        return isset($value['date_from'], $value['date_until'], $value['utc_from'], $value['utc_until'])
            && $value['date_from'] <= (string) $window->dateFrom
            && $value['date_until'] >= (string) $window->dateUntil
            && $value['utc_from'] <= $window->utcFrom->format('Y-m-d H:i:s.u')
            && $value['utc_until'] >= $window->utcUntil->format('Y-m-d H:i:s.u');
    }

    /** @param array<string,array{string,string,string,string}> $versions
     * @return list<string>|null
     */
    private function providerKeys(mixed $value, array $versions): ?array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return null;
        }
        $keys = [];
        foreach ($value as $key) {
            if (!\is_string($key) || !isset($versions[$key])) {
                return null;
            }
            $keys[] = $key;
        }

        return $keys;
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $document
     * @param array<string,array{string,string,string,string}> $versions
     */
    private function ineligible(array $row, array $document, string $environment, array $versions): bool
    {
        $candidate = $document['candidate'] ?? [];

        return 'ineligible' === ($candidate['disposition'] ?? null)
            && ($candidate['revision'] ?? null) === (string) $row['read_revision']
            && ($candidate['recovery_environment'] ?? null) === $this->signature(
                $environment,
                $versions,
                array_keys($versions),
            );
    }

    /** A classifier may retain a locked candidate, but never certify new coverage.
     * Uses the same revision/environment/header predicate as ordinary selection.
     *
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>|null
     */
    public function retained(array $row): ?array
    {
        return $this->current(
            $row,
            $this->document($row),
            null,
            $this->readFreshness->environment($this->providers),
            $this->providers->preparationVersions(),
        );
    }

    /** Safe requested-window availability, independent of source audit cleanliness.
     * @return array<string,mixed>
     */
    public function describe(string $root, ReadWindow $window): array
    {
        $environment = $this->readFreshness->environment($this->providers);
        $versions = $this->providers->preparationVersions();
        $row = $this->candidateOrderQueries->metadata([$root])[0] ?? throw new OperationFailed(
            'evaluation.context_changed', failureKind: FailureKind::Incomplete, failureCode: 'evaluation.incomplete',
        );
        $enabled = ClassificationCacheMode::OnWrite === $this->classificationMode;

        return $this->describeRow($row, $window, $environment, $versions, $enabled);
    }

    /** @param array<string,mixed> $row
     * @param array<string,array{string,string,string,string}> $versions
     *
     * @return array<string,mixed>
     */
    private function describeRow(
        array $row,
        ReadWindow $window,
        string $environment,
        array $versions,
        bool $enabled,
    ): array {
        $document = $this->document($row);
        $ready = $enabled && null !== $this->current($row, $document, $window, $environment, $versions);
        $disposition = $ready ? 'ready'
            : ($this->ineligible($row, $document, $environment, $versions) ? 'ineligible' : 'unavailable');
        $candidate = $document['candidate'] ?? [];
        $keys = $this->providerKeys($candidate['providers'] ?? null, $versions);
        $current = null !== $keys
            && ($candidate['environment'] ?? null) === $this->signature(
                $environment,
                $versions,
                $keys,
            );
        if ($this->building($candidate, $row, $current) && !$ready) {
            $disposition = 'building';
        }

        return [
            'ready' => $ready,
            'disposition' => $enabled ? $disposition : 'policy_disabled',
            'source_revision' => (string) $row['read_revision'],
            'candidate_revision' => $candidate['revision'] ?? null,
            'environment_current' => $current,
            'window_from' => $candidate['date_from'] ?? null,
            'window_until' => $candidate['date_until'] ?? null,
            'requested_from' => (string) $window->dateFrom,
            'requested_until' => (string) $window->dateUntil,
        ];
    }

    /** @param array<string,mixed> $candidate
     * @param array<string,mixed> $row
     */
    private function building(array $candidate, array $row, bool $environmentCurrent): bool
    {
        return $environmentCurrent && ($candidate['building'] ?? false)
            && ($candidate['revision'] ?? null) === (string) $row['read_revision'];
    }

    /** @return array<string,mixed> Operator-only scan; never part of a controlled hit. */
    public function summary(ReadWindow $window): array
    {
        $environment = $this->readFreshness->environment($this->providers);
        $versions = $this->providers->preparationVersions();
        $enabled = ClassificationCacheMode::OnWrite === $this->classificationMode;
        $counts = ['ready' => 0, 'building' => 0, 'ineligible' => 0, 'unavailable' => 0, 'policy_disabled' => 0];
        $after = '0';
        do {
            $rows = $this->candidateOrderQueries->metadataPage($after);
            foreach ($rows as $row) {
                $after = (string) $row['id'];
                ++$counts[$this->describeRow($row, $window, $environment, $versions, $enabled)['disposition']];
            }
        } while (500 === \count($rows));

        return [
            'window_from' => (string) $window->dateFrom,
            'window_until' => (string) $window->dateUntil,
            'roots' => $counts,
        ];
    }
}

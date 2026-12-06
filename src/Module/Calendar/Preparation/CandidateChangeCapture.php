<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Calendar\Persistence\CandidateOrderQueries;
use Calendify\Core\Module\Calendar\Persistence\RunCacheQueries;
use Calendify\Core\Module\Publishing\CandidateChanges;
use Calendify\Core\Shared\Operation\OperationMetadata;
use Calendify\Core\Shared\Operation\OperationScope;
use JsonException;
use LogicException;

/** Capture pending candidate changes inside the owning write; no preparation dependency. @internal */
final readonly class CandidateChangeCapture implements CandidateChanges
{
    public function __construct(
        private OperationScope $operationScope,
        private ClassificationCacheMode $classificationMode,
        private CandidateOrderQueries $candidateOrderQueries,
        private RunCacheQueries $runCacheQueries,
    ) {}

    /** Capture the old finite window before clearing readiness, including before source edge deletion.
     * @param list<string> $publications
     */
    public function changed(array $publications, bool $cacheOnly = false): void
    {
        if (ClassificationCacheMode::OnWrite !== $this->classificationMode) {
            return;
        }
        $queries = $this->candidateOrderQueries;
        $scopes = [] === $publications ? [] : $queries->changedScopes($publications);
        $this->capture($scopes, $cacheOnly);
    }

    /** @param array<string,list<string>> $scopes */
    private function capture(array $scopes, bool $cacheOnly): void
    {
        $operation = $this->operationScope->current();
        $queries = $this->candidateOrderQueries;
        if ($cacheOnly && null !== $operation) {
            $scopes = array_filter(
                $scopes,
                static fn(string $key): bool => !isset($operation->candidateProducing[substr($key, 1)]),
                \ARRAY_FILTER_USE_KEY,
            );
        }
        $roots = array_map(static fn(string $key): string => substr($key, 1), array_keys($scopes));
        if (null !== $operation && [] !== $roots) {
            // A date edit need not advance collection.read_revision. Capture the current
            // header under its write lock so another source writer cannot publish a newer
            // revision/window between this capture and the transactional scoped repair.
            foreach ($queries->metadata($roots, current: true) as $row) {
                $root = (string) $row['id'];
                if (!isset($operation->candidateChanges[$root])) {
                    $candidate = $this->prepared($row);
                    if (null === $candidate) {
                        continue;
                    }
                    $operation->candidateChanges[$root] = [
                        'metadata' => $candidate['metadata'],
                        'document' => $candidate['document'],
                        'contents' => [],
                        'whole' => false,
                        'cacheOnly' => true,
                    ];
                }
                $this->record($operation, $root, $scopes['c' . $root], $cacheOnly);
            }
        }
        if (!$cacheOnly) {
            $unprepared = array_values(
                array_diff($roots, array_map(strval(...), array_keys($operation->candidateChanges ?? []))),
            );
            $this->runCacheQueries->invalidateRootCoverage($unprepared);
        }
        $queries->invalidateRoots($roots);
    }

    /** @param array<string,mixed> $row
     * @return array{metadata:array<string,mixed>,document:array<string,mixed>}|null
     */
    private function prepared(array $row): ?array
    {
        try {
            $document = null === $row['metadata']
                ? []
                : json_decode(
                    (string) $row['metadata'],
                    true,
                    16,
                    \JSON_THROW_ON_ERROR,
                );
        } catch (JsonException) {
            return null;
        }
        if (!\is_array($document)) {
            return null;
        }
        $candidate = $document['candidate'] ?? null;
        unset($document['candidate']);

        return \is_array($candidate) && (($candidate['ready'] ?? false) || ($candidate['building'] ?? false))
        && ($candidate['revision'] ?? null) === (string) $row['read_revision'] ? [
            'metadata' => $candidate,
            'document' => $document,
        ] : null;
    }

    /** @param list<string> $publications */
    private function record(OperationMetadata $operation, string $root, array $publications, bool $cacheOnly): void
    {
        $change = $operation->candidateChanges[$root] ?? throw new LogicException('cache.change_not_registered');
        $change['cacheOnly'] = $change['cacheOnly'] && $cacheOnly;
        foreach ($publications as $publication) {
            if ($publication === $root) {
                $change['whole'] = true;
            } else {
                $change['contents'][$publication] = $publication;
            }
        }
        $operation->candidateChanges[$root] = $change;
    }

    /** Capture the affected child before an edge is removed or revised; a direct
     * membership edit is not a whole-graph source replacement.
     */
    public function membership(string $root, string $child): void
    {
        if (ClassificationCacheMode::OnWrite === $this->classificationMode) {
            $this->capture(['c' . $root => [$child]], false);
        }
    }
}

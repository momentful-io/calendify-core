<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Preparation;

use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Calendar\Fixed\CollectionClassification;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\ClassificationQueries;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\PublicationChangeMaintenance;
use Calendify\Core\Shared\Operation\OperationMetadata;
use Calendify\Core\Shared\Operation\OperationScope;
use Doctrine\DBAL\Connection;
use LogicException;

/** Transaction-local classification mutations and scheduling; metadata reads have no back edge. @internal */
final readonly class ClassificationMaintenance implements PublicationChangeMaintenance
{
    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private CandidateChangeCapture $candidateChangeCapture,
        private ClassificationQueries $classificationQueries,
        private CollectionReadMetadata $collectionReadMetadata,
        private ReadFreshness $readFreshness,
        private CollectionClassification $collectionClassification,
    ) {}

    /** @param list<string> $ids Changed publications, including affected collection roots. */
    public function invalidate(array $ids, bool $candidateChanges = true): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
        if ([] === $ids) {
            return;
        }
        if ($candidateChanges) {
            $this->candidateChangeCapture->changed($ids);
        }
        $queries = $this->classificationQueries;
        $operation = $this->operationScope->current();
        $roots = $queries->affectedRoots($ids);
        foreach ($roots as $root) {
            if (null !== $operation) {
                unset($operation->classificationDeltas[$root]);
            }
        }
        $changed = $this->pendingRoots($roots, $operation);
        if ([] !== $changed) {
            $queries->invalidateClassification($changed);
        }
    }

    /** @param list<string> $roots
     * @return list<string>
     */
    private function pendingRoots(array $roots, ?OperationMetadata $operation): array
    {
        $changed = [];
        foreach ($roots as $root) {
            if (isset($operation?->classificationChanges['c' . $root])) {
                continue;
            }
            $changed[] = $root;
            if (null !== $operation) {
                $operation->classificationChanges['c' . $root] = $root;
            }
        }

        return $changed;
    }

    /** Capture only sealed, current grouping before a pure leaf visibility mutation.
     * Existing root source fences serialize other members and edge changes.
     *
     * @param array<string,mixed> $before
     *
     * @return array<string,array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}>
     */
    public function captureVisibility(array $before): array
    {
        if ('content' !== $before['kind']
            || ClassificationCacheMode::OnWrite !== $this->collectionReadMetadata->mode()) {
            return [];
        }
        $operation = $this->operationScope->current();
        $queries = $this->classificationQueries;
        $state = $this->readFreshness->forMaintenance();
        $saved = [];
        foreach ($queries->survivingRoots($queries->affectedRoots([(string) $before['id']])) as $root) {
            if (!isset($operation?->classificationChanges['c' . $root])
                && null !== $value = $this->collectionReadMetadata->load($root, $state, current: true)) {
                $saved[$root] = $value;
            }
        }

        return $saved;
    }

    /** Remember grouping after the visibility invalidation; later unrelated invalidation removes it.
     * @param array<string,mixed> $before
     * @param array<string,array{ids:list<string>,guards:array<string,string>,direct:bool,fixed:bool,rules:bool,workRows?:int,temporalBounds?:array{native:bool,relative:bool,other:bool,recurrenceDays:?int}}> $saved
     */
    public function retainVisibility(array $before, string $visibility, array $saved): void
    {
        $operation = $this->operationScope->current();
        if (null === $operation) {
            return;
        }
        $source = $this->collectionClassification;
        foreach ($saved as $root => $metadata) {
            $root = (string) $root;
            if (isset($operation->classificationChanges['c' . $root])
                && null !== $delta = $source->visibility(
                    $root,
                    $before,
                    $visibility,
                    $metadata,
                )) {
                $operation->classificationDeltas[$root] = $delta;
            }
        }
    }

    /** Publish each changed collection once inside the source transaction, using current locked data. */
    public function flush(): void
    {
        $operation = $this->operationScope->current();
        if (null === $operation || [] === $operation->classificationChanges
            || ClassificationCacheMode::OnWrite !== $this->collectionReadMetadata->mode()) {
            return;
        }
        $queries = $this->classificationQueries;
        $source = $this->collectionClassification;
        $state = $this->readFreshness->forMaintenance();
        foreach (array_chunk(array_values($operation->classificationChanges), 500) as $batch) {
            foreach ($queries->survivingRoots($batch) as $root) {
                $this->collectionReadMetadata->publish(
                    $root,
                    $operation->classificationDeltas[$root] ?? $source->read($root, current: true),
                    $state,
                );
            }
        }
        $operation->classificationChanges = [];
        $operation->classificationDeltas = [];
    }
}

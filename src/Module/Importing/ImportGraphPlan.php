<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportPlacement;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Doctrine\DBAL\Connection;

/** Discover, lock in canonical order, then recheck the managed relation set. Ordinary and unchanged planning share the same lock, alias and edge invariants.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportGraphPlan
{
    private ImportMappings $mappings;

    /** @param array<string,list<array<string,mixed>>> $before Discovery only; current edges are rechecked after locks. */
    public function __construct(
        Connection $connection,
        private TypeRegistry $types,
        private PublicationQueries $publicationQueries,
        private Persistence\ReferenceQueries $referenceQueries,
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private PublicationAccess $publicationAccess,
        private Persistence\IdentityQueries $identityQueries,
        ?ImportMappings $mappings = null,
        private array $before = [],
    ) {
        $this->mappings = $mappings ?? new ImportMappings(
            connection: $connection,
            identityQueries: $this->identityQueries,
        );
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>
     */
    public function prepare(array $source, Identity $sourceId, ImportGraph $graph): array
    {
        [$kind, $root, $internal, $old] = $this->initial($source, $sourceId, $graph);
        [$identities, $desired] = $this->references($source, $sourceId, $graph);
        $context = $this->context($source, $sourceId, $graph, $identities, $desired);
        $identities += $this->oldParents($old);
        $identities[(string) $root] = $root;
        $rootRow = false;
        $parents = $this->lock($source, $root, $identities, $context, $rootRow);
        $contextRow = $this->contextRow($context, $parents, $graph);
        foreach (array_keys($desired) as $uuid) {
            if (!isset($parents[$uuid]) || 'collection' !== $parents[$uuid]['kind']) {
                throw new OperationFailed('import.unresolved_reference', failureCode: 'import.unresolved_reference');
            }
        }
        $current = $this->current($source, $kind, $internal, $parents);
        $main = null === $graph->main ? null : $this->resolve($source, $sourceId, $graph->main);
        if (null !== $main && !isset($desired[(string) $main])) {
            throw new OperationFailed('import.main_requires_membership');
        }

        return [
            'root' => $root,
            'kind' => $kind,
            'parents' => $parents,
            'desired' => $desired,
            'old' => $current,
            'main' => $main,
            'context' => $contextRow,
            'rootRow' => $rootRow,
        ];
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array{string, Identity, ?string, list<array<string, mixed>>}
     */
    private function initial(array $source, Identity $sourceId, ImportGraph $graph): array
    {
        $kind = $this->types->definition($graph->item->draft->type)->kind->value;
        if ('collection' === $kind && ([] !== $graph->parents || null !== $graph->main)) {
            throw new InvalidInput('import.content_graph_required');
        }
        $maps = $this->mappings;
        $mapping = $maps->find($source, $sourceId, $graph->item->key);
        $root = false === $mapping
            ? $graph->item->key->initialTarget($sourceId)
            : Identity::fromBytes(
                (string) $mapping['target_uuid'],
            );
        $old = 'content' === $kind && false !== $mapping ? ($this->before[$mapping['publication_id']] ?? $this->owned(
            (string) $source['id'],
            (string) $mapping['publication_id'],
            false,
        )) : [];

        return [$kind, $root, false === $mapping ? null : (string) $mapping['publication_id'], $old];
    }

    /** @return list<array<string, mixed>> */
    private function owned(string $source, string $child, bool $current): array
    {
        return $this->referenceQueries->ownedPlacements($source, $child, $current);
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array{array<string, Identity>, array<string, ImportPlacement>}
     */
    private function references(array $source, Identity $sourceId, ImportGraph $graph): array
    {
        $identities = [];
        $desired = [];
        foreach ($graph->parents as $placement) {
            $parent = $this->resolve($source, $sourceId, $placement->collection);
            if (isset($desired[(string) $parent])) {
                throw new OperationFailed('import.duplicate_graph_parent');
            }
            $identities[(string) $parent] = $parent;
            $desired[(string) $parent] = $placement;
        }

        return [$identities, $desired];
    }

    /** @param array<string, mixed> $source */
    private function resolve(array $source, Identity $sourceId, ExternalKey $key): Identity
    {
        $mapping = $this->mappings->find($source, $sourceId, $key);
        if (false === $mapping) {
            throw new OperationFailed('import.unresolved_reference', failureCode: 'import.unresolved_reference');
        }

        return Identity::fromBytes((string) $mapping['target_uuid']);
    }

    /** @param array<string,mixed> $source
     * @param array<string,Identity> $identities
     * @param array<string,ImportPlacement> $desired
     */
    private function context(
        array $source,
        Identity $sourceId,
        ImportGraph $graph,
        array &$identities,
        array &$desired,
    ): ?Identity {
        $type = $this->types->definition($graph->item->draft->type);
        if (null === $graph->context) {
            if (null !== $type->contextType) {
                throw new InvalidInput('publication.context_required');
            }

            return null;
        }
        if (null === $type->contextType) {
            throw new OperationFailed('publication.context_type_mismatch');
        }
        $context = $this->resolve($source, $sourceId, $graph->context);
        $identities[(string) $context] = $context;
        if (PublicationKind::Entry === $type->kind) {
            $desired[(string) $context] ??= new ImportPlacement($graph->context);
        }

        return $context;
    }

    /**
     * @param list<array<string, mixed>> $old
     *
     * @return array<string, Identity>
     */
    private function oldParents(array $old): array
    {
        $identities = [];
        foreach ($old as $row) {
            $uuid = $row['parent_uuid'] ?? $this->importPublicationQueries->oldParentUuid($row);
            if (false === $uuid) {
                throw new OperationFailed('import.unresolved_reference', failureCode: 'import.unresolved_reference');
            }
            $id = Identity::fromBytes((string) $uuid);
            $identities[(string) $id] = $id;
        }

        return $identities;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, Identity> $identities
     * @param array<string,mixed>|false $rootRow
     *
     * @return array<string, array<string, mixed>>
     */
    private function lock(
        array $source,
        Identity $root,
        array $identities,
        ?Identity $context,
        array|false &$rootRow,
    ): array {
        ksort($identities, \SORT_STRING);
        $parents = [];
        foreach ($identities as $text => $id) {
            $row = $this->publicationAccess->metadata($id, true);
            if ($text === (string) $root) {
                $rootRow = $row;
                continue;
            }
            if (false === $row || ('collection' !== $row['kind'] && $text !== (string) $context)
                || (string) $row['publisher_id'] !== (string) $source['publisher_id']) {
                throw new OperationFailed('import.unresolved_reference', failureCode: 'import.unresolved_reference');
            }
            $baseline = $this->baseline($source, $row);
            $parents[$text] = $row + ['baseline' => $baseline];
        }

        return $parents;
    }

    /** @param array<string,mixed> $source
     * @param array<string,mixed> $row
     *
     * @return array<string,mixed>
     */
    private function baseline(array $source, array $row): array
    {
        $baseline = $this->mappings->baseline($source, (string) $row['id']);
        if ((string) $row['publisher_id'] !== (string) $source['publisher_id']
            || $baseline['target_uuid'] !== $row['public_uuid']
            || (string) $baseline['last_target_version'] !== (string) $row['version']) {
            throw new OperationFailed('import.local_edit_conflict', failureCode: 'import.local_edit_conflict');
        }

        return $baseline;
    }

    /** @param array<string,array<string,mixed>> $parents
     * @return array<string,mixed>|null
     */
    private function contextRow(?Identity $context, array $parents, ImportGraph $graph): ?array
    {
        if (null === $context) {
            return null;
        }
        $parent = $parents[(string) $context] ?? throw new OperationFailed(
            'import.unresolved_reference',
            failureCode: 'import.unresolved_reference',
        );
        if (!$this->types
            ->definition($graph->item->draft->type)->acceptsCreationContext(
                $this->types->definition((string) $parent['type_key']),
            )) {
            throw new OperationFailed('publication.context_type_mismatch');
        }

        return $parent;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, array<string, mixed>> $parents
     *
     * @return list<array<string, mixed>>
     */
    private function current(array $source, string $kind, ?string $internal, array $parents): array
    {
        $current = 'content' === $kind && null !== $internal ? $this->owned((string) $source['id'], $internal, true)
            : [];
        $known = array_map(static fn(array $row): string => (string) $row['id'], $parents);
        foreach ($current as $row) {
            if (!\in_array((string) $row['collection_id'], $known, true)) {
                throw new OperationFailed('import.graph_plan_changed');
            }
        }

        return $current;
    }

    /** A homogeneous unchanged session block needs no definition/relationship writes.
     * Locks and alias/version/edge checks belong to this plan, just as for ordinary graphs.
     *
     * @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     *
     * @return array{context:array<string,mixed>,targets:array<string,array{ImportGraph,array<string,mixed>}>}|null
     */
    public function unchangedBlock(array $source, Identity $sourceId, array $graphs): ?array
    {
        if ([] === $graphs || \count($this->before) !== \count($graphs) || null === $graphs[0]->context) {
            return null;
        }
        $parent = $this->mappings->find($source, $sourceId, $graphs[0]->context);
        if (false === $parent) {
            return null;
        }
        $work = $this->unchangedTargets($source, $sourceId, $graphs, $parent);
        if (null === $work) {
            return null;
        }
        $parentUuid = (string) Identity::fromBytes($parent['target_uuid']);
        $rows = $this->publicationQueries->lockMetadata([$parentUuid, ...array_keys($work)]);
        if (\count($rows) !== \count($work) + 1) {
            throw new OperationFailed('import.target_conflict');
        }
        $this->mappings->prefetchBaselines($source, array_map(strval(...), array_column($rows, 'id')));
        foreach ($rows as $row) {
            $this->baseline($source, $row);
        }

        return $this->unchangedCurrentTargets($source, $parent, $work, $rows);
    }

    /** @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     * @param array<string,mixed> $parent
     *
     * @return array<string,array{ImportGraph,array<string,mixed>}>|null
     */
    private function unchangedTargets(array $source, Identity $sourceId, array $graphs, array $parent): ?array
    {
        $work = [];
        $context = $graphs[0]->context;
        $parentUuid = (string) Identity::fromBytes($parent['target_uuid']);
        foreach ($graphs as $graph) {
            if (!$this->simpleSession($graph, $source, $sourceId, $context)) {
                return null;
            }
            $mapping = $this->mappings->find($source, $sourceId, $graph->item->key);
            if (false === $mapping
                || !hash_equals(
                    (string) $mapping['last_source_hash'],
                    $graph->sourceHash($sourceId),
                )) {
                return null;
            }
            $uuid = (string) Identity::fromBytes($mapping['target_uuid']);
            $old = $this->before[$mapping['publication_id']] ?? [];
            if ($uuid === $parentUuid || isset($work[$uuid]) || 1 !== \count($old)) {
                return null;
            }
            if ([(string) $parent['publication_id'], 0, $graph->item->feedUid] !== [
                (string) $old[0]['collection_id'],
                (int) $old[0]['position'],
                $mapping['feed_uid'],
            ]) {
                return null;
            }
            $work[$uuid] = [$graph, $mapping];
        }

        return $work;
    }

    /** @param array<string,mixed> $source */
    private function simpleSession(ImportGraph $graph, array $source, Identity $sourceId, ?ExternalKey $context): bool
    {
        $draft = $graph->item->draft;

        return [[], [], null] === [$graph->aliases, $graph->parents, $graph->main]
            && [SessionType::KEY, 'published', $source['publisher_uuid']] === [
                $draft->type,
                $draft->state,
                $draft->publisher->bytes(),
            ]
            && null !== $graph->context
            && $graph->context->document($sourceId) === $context?->document($sourceId);
    }

    /** @param array<string,mixed> $source
     * @param array<string,mixed> $parent
     * @param array<string,array{ImportGraph,array<string,mixed>}> $work
     * @param array<string,array<string,mixed>> $rows
     *
     * @return array{context:array<string,mixed>,targets:array<string,array{ImportGraph,array<string,mixed>}>}|null
     */
    private function unchangedCurrentTargets(array $source, array $parent, array $work, array $rows): ?array
    {
        $parentUuid = (string) Identity::fromBytes($parent['target_uuid']);
        $root = $rows[$parentUuid];
        if ((string) $root['id'] !== (string) $parent['publication_id'] || 'collection' !== $root['kind']
            || !$this->types
                ->definition(SessionType::KEY)->acceptsCreationContext(
                    $this->types->definition((string) $root['type_key']),
                )) {
            return null;
        }
        if (!$this->unchangedEdges($source, (string) $root['id'])) {
            return null;
        }
        $targets = [];
        foreach ($work as $uuid => [$graph, $map]) {
            $child = $rows[$uuid];
            if ([(string) $map['publication_id'], SessionType::KEY, 'content'] !== [
                (string) $child['id'],
                $child['type_key'],
                $child['kind'],
            ]) {
                throw new OperationFailed('import.target_conflict');
            }
            if (null !== $child['main_collection_id']
                || (string) $child['canonical_schedule_id'] !== (string) $root['id']) {
                return null;
            }
            $targets[$uuid] = [$graph, $child];
        }

        return ['context' => $root, 'targets' => $targets];
    }

    /** Current edges, independent of pre-discovery, after the complete publication union is locked.
     * @param array<string,mixed> $source
     */
    private function unchangedEdges(array $source, string $parent): bool
    {
        $current = $this->referenceQueries->ownedPlacementBatch(
            (string) $source['id'],
            array_map(strval(...), array_keys($this->before)),
            true,
        );
        foreach ($current as $edges) {
            foreach ($edges as $edge) {
                if ((string) $edge['collection_id'] !== $parent) {
                    throw new OperationFailed('import.graph_plan_changed');
                }
            }
            if (1 !== \count($edges) || 0 !== (int) $edges[0]['position']) {
                return false;
            }
        }

        return true;
    }

    /** A current simple canonical edge needs no synchronization when the item hash is unchanged.
     * @param array<string,mixed> $plan
     */
    public function unchangedRelationships(ImportGraph $graph, array $plan): bool
    {
        $row = $plan['rootRow'];
        if (false === $row || null === $plan['context'] || 1 !== \count($plan['old'])) {
            return false;
        }

        return SessionType::KEY === $graph->item->draft->type
            && [[], [], null] === [$graph->aliases, $graph->parents, $graph->main]
            && null === $row['main_collection_id']
            && (string) $row['canonical_schedule_id'] === (string) $plan['context']['id']
            && [(string) $plan['context']['id'], 0] === [
                (string) $plan['old'][0]['collection_id'],
                (int) $plan['old'][0]['position'],
            ];
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Builtin\Type\SessionType;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Extension\Contract\Import\ImportMediaPlacement;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Importing\ImportAliasWorkflow;
use Calendify\Core\Module\Importing\ImportDefinitions;
use Calendify\Core\Module\Importing\ImportGraphEdges;
use Calendify\Core\Module\Importing\ImportGraphPlan;
use Calendify\Core\Module\Importing\ImportItemWorkflow;
use Calendify\Core\Module\Importing\ImportMappings;
use Calendify\Core\Module\Importing\Persistence\IdentityQueries;
use Calendify\Core\Module\Importing\Persistence\ImportPublicationQueries;
use Calendify\Core\Module\Importing\Persistence\ReferenceQueries;
use Calendify\Core\Module\Media\MediaAccess;
use Calendify\Core\Module\Media\MediaUses;
use Calendify\Core\Module\Media\Persistence\MediaQueries;
use Calendify\Core\Module\Publishing\EventRelationWorkflow;
use Calendify\Core\Module\Publishing\MainCollectionWorkflow;
use Calendify\Core\Module\Publishing\Membership\MembershipEdits;
use Calendify\Core\Module\Publishing\Membership\MembershipWorkflow;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use Generator;
use Psr\Clock\ClockInterface;

/** Coordinate a complete graph and final shared baselines. Its caller advances the source clock.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportGraphWorkflow
{
    public function __construct(
        private MainCollectionWorkflow $mainCollectionWorkflow,
        private ImportDefinitions $definitions,
        private Connection $connection,
        private TypeRegistry $types,
        private ClockInterface $clock,
        private int $maxCollections,
        private int $maxMembers,
        private OperationLog $operationLog,
        private TopologyLock $topologyLock,
        private ActionAccess $actionAccess,
        private ReferenceQueries $referenceQueries,
        private EventRelationWorkflow $eventRelationWorkflow,
        private MediaAccess $mediaAccess,
        private MediaQueries $mediaQueries,
        private MediaUses $mediaUses,
        private ImportPublicationQueries $importPublicationQueries,
        private PublicationQueries $publicationQueries,
        private PublicationAccess $publicationAccess,
        private IdentityQueries $identityQueries,
        private MembershipEdits $membershipEdits,
        private MembershipWorkflow $membershipWorkflow,
        private CollectionPeriods $collectionPeriods,
        private InheritanceScope $inheritanceScope = InheritanceScope::SamePublisher,
    ) {
        if ($maxCollections < 1 || $maxMembers < 1) {
            throw new InvalidInput('limits.invalid');
        }
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /** @template T
     * @param list<ImportGraph> $graphs
     * @param callable():T $operation
     *
     * @return T
     */
    public function withTopology(array $graphs, callable $operation): mixed
    {
        return $this->requiresTopology($graphs)
            ? ($this->topologyLock)->run($operation)
            : $operation();
    }

    /** @param list<ImportGraph> $graphs */
    public function requiresTopology(array $graphs): bool
    {
        foreach ($graphs as $graph) {
            $key = $graph->item->draft->type;
            if (null !== $this->types->find($key) && null !== $this->types->definition($key)->contextType) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array{id: Identity, version: string, changed: bool, warnings:list<string>,internal:string,timeChanged:bool}
     */
    public function apply(AuthenticatedAccount $actor, Identity $sourceId, array $source, ImportGraph $graph): array
    {
        $this->lockMedia($actor, [$graph]);

        return $this->withTimeWarnings([$this->applyPrepared($actor, $sourceId, $source, $graph)])[0];
    }

    /** Original guards precede publication locks, including unchanged-source retries.
     * @param list<ImportGraph> $graphs
     */
    private function lockMedia(AuthenticatedAccount $actor, array $graphs): void
    {
        $assets = [];
        foreach ($graphs as $graph) {
            foreach ($graph->media as $placement) {
                $input = $this->mediaInput($placement);
                if (null !== $placement->asset) {
                    $assets[(string) $placement->asset][] = $input;
                }
            }
        }
        if ([] === $assets) {
            return;
        }
        ksort($assets, \SORT_STRING);
        $access = $this->mediaAccess;
        $account = $access->account($actor, true);
        $store = $this->mediaQueries;
        foreach ($assets as $inputs) {
            $row = $store->metadata($inputs[0]->asset, true)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            $access->require($actor, $account, $row, CoreAction::MediaUse->value);
            $access->ready($row);
            foreach ($inputs as $input) {
                $access->version($row, $input->assetVersion);
            }
        }
    }

    private function mediaInput(ImportMediaPlacement $placement): MediaUseInput
    {
        return new MediaUseInput(
            $placement->asset ?? Identity::create(), $placement->assetVersion ?? '1', $placement->slot,
            new MediaText($placement->locale, $placement->alt, $placement->caption), $placement->crop,
        );
    }

    /** @template TKey of array-key
     * @param array<TKey,array{id:Identity,version:string,changed:bool,warnings:list<string>,internal:string,timeChanged:bool}> $writes
     *
     * @return array<TKey,array{id:Identity,version:string,changed:bool,warnings:list<string>,internal:string,timeChanged:bool}>
     */
    private function withTimeWarnings(array $writes): array
    {
        $changed = array_column(array_filter($writes, static fn(array $write): bool => $write['timeChanged']),
            'internal');
        if ([] === $changed) {
            return $writes;
        }
        $warnings = $this->eventRelationWorkflow->timeWarningsFor($changed);
        foreach ($writes as &$write) {
            $write['warnings'] = array_values(
                array_unique([...$write['warnings'], ...($warnings[$write['internal']] ?? [])]),
            );
        }
        unset($write);

        return $writes;
    }

    /** @param array<string,mixed> $source
     * @param array<string,list<array<string,mixed>>> $before
     *
     * @return array{id:Identity,version:string,changed:bool,warnings:list<string>,internal:string,timeChanged:bool}
     *                                                                                                               Apply definition, edge, media and alias effects atomically, including the unchanged guard
     *
     * @SuppressWarnings("PHPMD.CyclomaticComplexity")
     */
    private function applyPrepared(
        AuthenticatedAccount $actor,
        Identity $sourceId,
        array $source,
        ImportGraph $graph,
        ?ImportMappings $mappings = null,
        array $before = [],
    ): array {
        $mappings ??= new ImportMappings(connection: $this->connection, identityQueries: $this->identityQueries);
        $planner = new ImportGraphPlan(
            connection: $this->connection,
            types: $this->types,
            publicationQueries: $this->publicationQueries,
            referenceQueries: $this->referenceQueries,
            importPublicationQueries: $this->importPublicationQueries,
            publicationAccess: $this->publicationAccess,
            identityQueries: $this->identityQueries,
            mappings: $mappings,
            before: $before,
        );
        $plan = $planner->prepare($source, $sourceId, $graph);
        $hash = $graph->sourceHash($sourceId);
        $item = $this->resolvedItem($graph, $plan);
        $root = (new ImportItemWorkflow(
            definitions: $this->definitions,
            connection: $this->connection,
            types: $this->types,
            maxCollections: $this->maxCollections,
            operationLog: $this->operationLog,
            importPublicationQueries: $this->importPublicationQueries,
            identityQueries: $this->identityQueries,
            mappings: $mappings,
        ))->apply($actor, $sourceId, $source, $item, $this->clock->now(), $hash, $plan['context']);
        if (!$root['changed'] && $planner->unchangedRelationships($graph, $plan)) {
            return $root;
        }
        $edges = (new ImportGraphEdges(
            maxMembers: $this->maxMembers,
            publicationAccess: $this->publicationAccess,
            membershipEdits: $this->membershipEdits,
            membershipWorkflow: $this->membershipWorkflow,
            importPublicationQueries: $this->importPublicationQueries,
            mainCollectionWorkflow: $this->mainCollectionWorkflow,
            inheritanceScope: $this->inheritanceScope,
        ))->synchronize($actor, $root['id'], $root['version'], $plan, $source['authority']);
        $changed = $root['changed'] || $edges['changed'];
        $version = $changed ? $this->applyMedia($actor, $root['id'], $edges['version'], $graph) : $edges['version'];
        // Item work already saved this graph hash/feed UID at its returned version.
        // Only a later edge/media version change needs another alias advancement.
        if ($changed && $version !== $root['version']) {
            $mappings->advance($source, $root['internal'], $hash, $version, $graph->item->feedUid);
        }
        $this->advanceParents($source, $plan, $edges['parents'], $root['changed'], $mappings);
        foreach ($graph->aliases as $alias) {
            $added = (new ImportAliasWorkflow(
                connection: $this->connection,
                types: $this->types,
                operationLog: $this->operationLog,
                publicationAccess: $this->publicationAccess,
                actionAccess: $this->actionAccess,
                identityQueries: $this->identityQueries,
                mappings: $mappings,
            ))->bind($source, $sourceId, $root['id'], $version, $alias, $this->clock->now());
            $changed = $changed || $added;
        }
        if ($changed) {
            $this->operationLog->record(
                'import.graph_apply',
                'success',
                $this->clock->now(),
                $source['authority'],
                $root['id'],
                resourceVersion: $version,
            );
        }

        return [
            'id' => $root['id'],
            'version' => $version,
            'changed' => $changed,
            'warnings' => array_values(array_unique([...$root['warnings'], ...$edges['warnings']])),
            'internal' => $root['internal'],
            'timeChanged' => $root['timeChanged'] && EventType::KEY === $graph->item->draft->type,
        ];
    }

    /** @param array<string,mixed> $plan */
    private function resolvedItem(ImportGraph $graph, array $plan): ImportPublication
    {
        if (null === $plan['context']) {
            return $graph->item;
        }
        $item = $graph->item;
        $parent = $plan['context'];

        return new ImportPublication(
            $item->entity, $item->technicalId,
            $item->draft->withContext(
                Identity::fromBytes((string) $parent['public_uuid']),
                (string) $parent['version'],
            ), $item->feedUid, $item->key->scope,
        );
    }

    private function applyMedia(
        AuthenticatedAccount $actor,
        Identity $publication,
        string $version,
        ImportGraph $graph,
    ): string {
        if ([] === $graph->media) {
            return $version;
        }
        $uses = $this->mediaUses;
        foreach ($graph->media as $placement) {
            $write = null === $placement->asset
                ? $uses->removeInTransaction($actor, $publication, $version, $placement->slot, $placement->locale)
                : $uses->placeInTransaction($actor, $publication, $version, $this->mediaInput($placement));
            $version = $write->version;
        }

        return $version;
    }

    /** @param array<string,mixed> $source
     * @param array<string,mixed> $plan
     * @param list<string> $parents
     */
    private function advanceParents(
        array $source,
        array $plan,
        array $parents,
        bool $definitionChanged,
        ImportMappings $mappings,
    ): void {
        $changedParents = $parents;
        if ($definitionChanged && null !== $plan['context'] && 'content' === $plan['context']['kind']) {
            $changedParents[] = (string) Identity::fromBytes((string) $plan['context']['public_uuid']);
        }
        foreach (array_unique($changedParents) as $uuid) {
            $parent = $plan['parents'][$uuid];
            $version = (string) $this->importPublicationQueries->versionOf((string) $parent['id']);
            $baseline = $parent['baseline'];
            $mappings->advance(
                $source,
                (string) $parent['id'],
                (string) $baseline['last_source_hash'],
                $version,
                null === $baseline['feed_uid'] ? null : (string) $baseline['feed_uid'],
            );
        }
    }

    /** Prelock all originals before any publication in this atomic unit.
     * @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     *
     * @return array<string,array{id:Identity,version:string,changed:bool,warnings:list<string>,internal:string,timeChanged:bool}>
     */
    public function applyAtomic(AuthenticatedAccount $actor, Identity $sourceId, array $source, array $graphs): array
    {
        return $this->actionAccess->withLockedGrants(
            fn(): array
                => $this->collectionPeriods->batch(
                    fn(): array => $this->applyBatch($actor, $sourceId, $source, $graphs),
                ),
        );
    }

    /** @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     *
     * @return array<string,array{id:Identity,version:string,changed:bool,warnings:list<string>,internal:string,timeChanged:bool}>
     */
    private function applyBatch(AuthenticatedAccount $actor, Identity $sourceId, array $source, array $graphs): array
    {
        $this->lockMedia($actor, $graphs);
        $mappings = $this->batchMappings($sourceId, $graphs);
        $before = $this->unchangedPlacements($source, $sourceId, $graphs, $mappings);
        $writes = [];
        foreach ($this->groups($graphs, $source, $sourceId, $mappings, $before) as $group) {
            $skip = $this->unchangedBlock($actor, $source, $sourceId, $group, $mappings, $before);
            foreach ($group as $graph) {
                $id = $mappings->find($source, $sourceId, $graph->item->key);
                $uuid = false === $id ? '' : (string) Identity::fromBytes($id['target_uuid']);
                $result = $skip[$uuid] ?? $this->applyPrepared($actor, $sourceId, $source, $graph, $mappings, $before);
                $key = (string) $result['id'];
                if (isset($writes[$key])) {
                    throw new OperationFailed('import.duplicate_graph_target');
                }
                $writes[$key] = $result;
            }
        }

        return $this->withTimeWarnings($writes);
    }

    /** @param list<ImportGraph> $graphs */
    private function batchMappings(Identity $source, array $graphs): ImportMappings
    {
        $mappings = new ImportMappings(connection: $this->connection, identityQueries: $this->identityQueries);
        $mappings->prefetchGraphs($source, $graphs);

        return $mappings;
    }

    /** @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function unchangedPlacements(
        array $source,
        Identity $sourceId,
        array $graphs,
        ImportMappings $mappings,
    ): array {
        $before = [];
        foreach ($graphs as $candidate) {
            if ([SessionType::KEY, [], null, []] !== [
                $candidate->item->draft->type,
                $candidate->parents,
                $candidate->main,
                $candidate->aliases,
            ]) {
                continue;
            }
            $mapping = $mappings->find($source, $sourceId, $candidate->item->key);
            if ($mapping && hash_equals((string) $mapping['last_source_hash'], $candidate->sourceHash($sourceId))) {
                $before[(string) $mapping['publication_id']] = [];
            }
        }
        $references = $this->referenceQueries;

        return $references->ownedPlacementBatch(
            (string) $source['id'],
            array_map(strval(...), array_keys($before)),
            false,
        );
    }

    /** Consecutive unchanged scopes keep the original graph/provider callback order.
     * @param list<ImportGraph> $graphs
     * @param array<string,mixed> $source
     * @param array<string,list<array<string,mixed>>> $before
     *
     * @return Generator<int,list<ImportGraph>>
     */
    private function groups(
        array $graphs,
        array $source,
        Identity $sourceId,
        ImportMappings $mappings,
        array $before,
    ): Generator {
        $pending = [];
        $previous = null;
        foreach ($graphs as $graph) {
            $mapping = $mappings->find($source, $sourceId, $graph->item->key);
            $key = false !== $mapping && isset($before[$mapping['publication_id']]) ? $graph->context?->hash($sourceId)
                : null;
            if ([] !== $pending && (null === $key || $previous !== $key)) {
                yield $pending;
                $pending = [];
            }
            $pending[] = $graph;
            $previous = $key;
        }
        if ([] !== $pending) {
            yield $pending;
        }
    }

    /** @param array<string,mixed> $source
     * @param list<ImportGraph> $graphs
     * @param array<string,list<array<string,mixed>>> $before
     *
     * @return array<string,array{id:Identity,internal:string,version:string,changed:bool,warnings:list<string>,timeChanged:bool}>|null
     */
    private function unchangedBlock(
        AuthenticatedAccount $actor,
        array $source,
        Identity $sourceId,
        array $graphs,
        ImportMappings $maps,
        array $before,
    ): ?array {
        $targets = [];
        foreach ($graphs as $graph) {
            $mapping = $maps->find($source, $sourceId, $graph->item->key);
            if (false !== $mapping && isset($before[$mapping['publication_id']])) {
                $targets[(string) $mapping['publication_id']] = $before[$mapping['publication_id']];
            }
        }
        $plan = (new ImportGraphPlan(
            connection: $this->connection,
            types: $this->types,
            publicationQueries: $this->publicationQueries,
            referenceQueries: $this->referenceQueries,
            importPublicationQueries: $this->importPublicationQueries,
            publicationAccess: $this->publicationAccess,
            identityQueries: $this->identityQueries,
            mappings: $maps,
            before: $targets,
        ))->unchangedBlock($source, $sourceId, $graphs);
        if (null === $plan) {
            return null;
        }
        $authority = $this->actionAccess;
        $type = $this->types->definition(SessionType::KEY);
        $children = array_column($plan['targets'], 1);
        foreach ([$type->manageAction, $type->publishAction] as $action) {
            $authority->requirePublications($source['authority'], $action, $children);
        }
        $linked = array_values(array_filter($children, static function (array $child) use ($plan): bool {
            $uuid = (string) Identity::fromBytes($child['public_uuid']);

            return null !== $plan['targets'][$uuid][0]->item->draft->website;
        }));
        if ([] !== $linked) {
            $authority->requirePublications(
                $source['authority'],
                $type->linkAction ?? throw new OperationFailed('publication.website_not_supported'),
                $linked,
            );
        }
        $root = $plan['context'];
        $output = [];
        foreach ($plan['targets'] as $uuid => [$graph, $child]) {
            $draft = $graph->item->draft->withContext(
                Identity::fromBytes($root['public_uuid']),
                (string) $root['version'],
            );
            $this->types->validatePayload($draft->type, $draft->payload);
            $this->types->validate($draft, $actor->id);
            $output[$uuid] = [
                'id' => Identity::fromBytes($child['public_uuid']),
                'internal' => (string) $child['id'],
                'version' => (string) $child['version'],
                'changed' => false,
                'warnings' => [],
                'timeChanged' => false,
            ];
        }

        return $output;
    }

    /** Machine schemas only; current actions and provider callbacks remain in apply. */
    public function validatePayload(ImportGraph $graph): void
    {
        $this->types->validatePayload($graph->item->draft->type, $graph->item->draft->payload);
    }
}

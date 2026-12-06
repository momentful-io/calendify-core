<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Shared\Extension\TypeRegistry;

/** Validate the complete desired source state without hydrating bodies or changing definitions.
 * @internal
 */
final readonly class ImportDesiredTargets
{
    public function __construct(
        private TypeRegistry $types,
        private ImportMappings $mappings,
        private ActionAccess $actionAccess,
    ) {}

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, string> Current target UUID -> internal reference
     */
    public function resolve(array $source, Identity $sourceId, ImportPlan $plan): array
    {
        $resolved = [];
        foreach ($plan->batch->graphs as $graph) {
            $row = $this->mappings->find($source, $sourceId, $graph->item->key)
                ?: throw new OperationFailed(
                    'import.unresolved_reference', failureCode: 'import.unresolved_reference',
                );
            $uuid = (string) Identity::fromBytes((string) $row['target_uuid']);
            if (isset($resolved[$uuid])) {
                throw new OperationFailed('import.duplicate_manifest_target');
            }
            $resolved[$uuid] = (string) $row['publication_id'];
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, array<string, mixed>> $locked Publication UUID -> current locked metadata
     *
     * @return list<string> Desired internal publication references
     */
    public function validate(array $source, Identity $sourceId, ImportPlan $plan, array $locked): array
    {
        $mappings = $this->mappings;
        $desired = [];
        $groups = [];
        foreach ($plan->batch->graphs as $graph) {
            $mapping = $mappings->find($source, $sourceId, $graph->item->key)
                ?: throw new OperationFailed(
                    'import.unresolved_reference', failureCode: 'import.unresolved_reference',
                );
            $uuid = (string) Identity::fromBytes((string) $mapping['target_uuid']);
            $row = $locked[$uuid] ?? throw new OperationFailed('import.reconciliation_plan_changed');
            $internal = (string) $row['id'];
            if (isset($desired[$internal])) {
                throw new OperationFailed('import.duplicate_manifest_target');
            }
            $this->target($source, $row, $graph->item->draft->type);
            $baseline = $mappings->baseline($source, $internal);
            if ($baseline['target_uuid'] !== $row['public_uuid']
                || (string) $baseline['last_target_version'] !== (string) $row['version']) {
                throw new OperationFailed('import.local_edit_conflict', failureCode: 'import.local_edit_conflict');
            }
            if (!hash_equals((string) $baseline['last_source_hash'], $graph->sourceHash($sourceId))) {
                throw new OperationFailed('import.manifest_state_changed');
            }
            $def = $this->types->definition((string) $row['type_key']);
            $groups[$def->manageAction][] = $row;
            if ('published' === $graph->item->draft->state) {
                $groups[$def->publishAction][] = $row;
            }
            $desired[$internal] = true;
        }
        $access = $this->actionAccess;
        foreach ($groups as $action => $rows) {
            $access->requirePublications($source['authority'], $action, $rows);
        }
        $this->dependencies($source, $sourceId, $plan, $desired);

        return array_map(static fn(int|string $id): string => (string) $id, array_keys($desired));
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $row
     */
    private function target(array $source, array $row, string $type): void
    {
        $definition = $this->types->definition($type);
        if ((string) $row['publisher_id'] !== (string) $source['publisher_id'] || $row['type_key'] !== $type
            || $row['kind'] !== $definition->kind->value) {
            throw new OperationFailed('import.target_conflict');
        }
    }

    /**
     * @param array<string, mixed> $source
     * @param array<int|string, true> $desired
     */
    private function dependencies(array $source, Identity $sourceId, ImportPlan $plan, array $desired): void
    {
        $mappings = $this->mappings;
        foreach ($plan->batch->graphs as $graph) {
            foreach ($graph->parents as $parent) {
                $reference = $mappings->find($source, $sourceId, $parent->collection)
                    ?: throw new OperationFailed(
                        'import.unresolved_reference', failureCode: 'import.unresolved_reference',
                    );
                if (!isset($desired[(string) $reference['publication_id']])) {
                    throw new OperationFailed('import.manifest_dependency_missing');
                }
            }
        }
    }
}

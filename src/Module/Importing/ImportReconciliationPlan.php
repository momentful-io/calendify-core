<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Publishing\Deletion\DeletionAccess;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Doctrine\DBAL\Connection;

/** Discover resources, lock their complete union in UUID order, then recheck current references.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ImportReconciliationPlan
{
    public function __construct(
        private Connection $connection,
        private TypeRegistry $types,
        private Persistence\ReferenceQueries $referenceQueries,
        private PublicationQueries $publicationQueries,
        private DeletionAccess $deletionAccess,
        private Persistence\IdentityQueries $identityQueries,
        private ActionAccess $actionAccess,
    ) {}

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array{plan: ?DeletionPlan, rows: array<string, array<string, mixed>>}
     */
    public function prepare(array $source, Identity $sourceId, ImportPlan $input): array
    {
        $owned = $this->owned($source);
        $mappings = new ImportMappings(connection: $this->connection, identityQueries: $this->identityQueries);
        $mappings->prefetchGraphs($sourceId, $input->batch->graphs);
        $validator = new ImportDesiredTargets(
            types: $this->types,
            mappings: $mappings,
            actionAccess: $this->actionAccess,
        );
        $desired = $validator->resolve($source, $sourceId, $input);
        $missing = array_diff_key($owned, $desired);
        if (\count($missing) > 1000) {
            throw new OperationFailed('import.reconciliation_bounds');
        }
        $missingInternal = array_values($missing);
        $before = $this->related($missingInternal, false);
        $ids = array_keys($owned);
        $ids = array_merge($ids, $this->uuids([...$before['parents'], ...$before['clearMain']]));
        $rows = $this->lock($ids);
        $mappings->prefetchBaselines($source, array_values($owned));
        $validator->validate($source, $sourceId, $input, $rows);
        $current = $this->related($missingInternal, true);
        $targets = $this->versions($missingInternal, $rows);
        $parents = $this->versions($current['parents'], $rows);
        $clearMain = $this->versions($current['clearMain'], $rows);
        $this->baselines($source, $owned, $rows, $mappings);
        $plan = [] === $targets ? null : new DeletionPlan($targets, $parents, $clearMain);
        if (null !== $plan) {
            $this->deletionAccess->resources($source['authority'], $plan);
        }

        return ['plan' => $plan, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, string>
     */
    private function owned(array $source): array
    {
        return $this->referenceQueries->ownedPublications($source);
    }

    /**
     * @param list<string> $targets
     *
     * @return array{parents: list<string>, clearMain: list<string>}
     */
    private function related(array $targets, bool $current): array
    {
        return $this->referenceQueries->relatedReferences($targets, $current);
    }

    /**
     * @param list<string> $internal
     *
     * @return list<string>
     */
    private function uuids(array $internal): array
    {
        return $this->referenceQueries->publicUuids($internal);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string, mixed>>
     */
    private function lock(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $rows = $this->publicationQueries->lockMetadata($ids);
        if (\count($rows) !== \count($ids)) {
            throw new OperationFailed('import.reconciliation_plan_changed');
        }

        return $rows;
    }

    /**
     * @param list<string> $internal
     * @param array<string, array<string, mixed>> $rows
     *
     * @return array<string, string>
     */
    private function versions(array $internal, array $rows): array
    {
        $byInternal = [];
        foreach ($rows as $uuid => $row) {
            $byInternal[(string) $row['id']] = $uuid;
        }
        $result = [];
        foreach ($internal as $id) {
            $uuid = $byInternal[$id] ?? throw new OperationFailed('import.reconciliation_plan_changed');
            $result[$uuid] = (string) $rows[$uuid]['version'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, string> $owned
     * @param array<string, array<string, mixed>> $rows
     */
    private function baselines(array $source, array $owned, array $rows, ImportMappings $mappings): void
    {
        foreach ($owned as $uuid => $internal) {
            $baseline = $mappings->baseline($source, $internal);
            $row = $rows[$uuid];
            if ((string) $row['publisher_id'] !== (string) $source['publisher_id']
                || $baseline['target_uuid'] !== $row['public_uuid']
                || (string) $baseline['last_target_version'] !== (string) $row['version']) {
                throw new OperationFailed('import.local_edit_conflict', failureCode: 'import.local_edit_conflict');
            }
        }
    }
}

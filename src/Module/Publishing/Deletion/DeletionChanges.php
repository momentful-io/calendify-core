<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Deletion;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Module\Publishing\Persistence\EventRelationQueries;
use Calendify\Core\Module\Publishing\PublicationChangeMaintenance;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;

/** Atomic Core reference maintenance. Affected private row counts are deliberately ignored.
 * @internal
 */
final readonly class DeletionChanges
{
    public function __construct(
        private OperationLog $operationLog,
        private PublicationChangeMaintenance $classificationMaintenance,
        private DeletionQueries $deletionQueries,
        private EventRelationQueries $eventRelationQueries,
        private CollectionPeriods $collectionPeriods,
    ) {}

    /**
     * @param list<string> $targets
     * @param list<string> $parents
     * @param list<string> $clearMain
     * @param list<string> $grantRecipients
     */
    public function erase(
        array $targets,
        array $parents,
        array $clearMain,
        array $grantRecipients,
        DateTimeImmutable $now,
    ): void {
        try {
            $this->removeRelations($targets, $now);
            $this->classificationMaintenance->invalidate($targets);
            $this->deletionQueries->removeSelections($targets);
            $this->deletionQueries->removeSubscriptions($targets);
            $this->clearMain([...$clearMain, ...$targets]);
            $this->deletionQueries->removePlacements($targets);
            $this->deletionQueries->clearSchedules($targets);
            $this->deletionQueries->clearContexts($targets);
            $this->advance($parents, $now);
            $this->advance($clearMain, $now);
            $this->deletionQueries->removeCredentials($targets);
            $this->deletionQueries->removeGrants($targets);
            $this->invalidate($grantRecipients);
            $this->deletionQueries->removeCoverage($targets);
            $this->deletionQueries->removeOverrides($targets);
            $this->deletionQueries->removeOccurrences($targets);
            $this->deletionQueries->removeRules($targets);
            $this->deletionQueries->removePublications($targets);
            $this->collectionPeriods->changed($parents);
        } catch (ForeignKeyConstraintViolationException) {
            // An undeclared installed extension/reference is a failed whole plan, never data loss.
            throw new OperationFailed('deletion.references_require_resolution');
        }
    }

    /** Semantic links do not grant a foreign source owner a veto over target deletion.
     * @param list<string> $targets
     */
    private function removeRelations(array $targets, DateTimeImmutable $now): void
    {
        $queries = $this->eventRelationQueries;
        $sources = $queries->sourcesForTargets($targets);
        $queries->removeForPublications($targets);
        $this->advance($sources, $now);
        $this->classificationMaintenance->invalidate($sources);
        if ([] !== $sources) {
            $this->operationLog->record('publication.relation_cleanup', 'success', $now);
        }
    }

    /** @param list<string> $ids */
    private function advance(array $ids, DateTimeImmutable $now): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->deletionQueries->advanceRelated($now, $chunk);
        }
    }

    /** @param list<string> $ids */
    private function invalidate(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->deletionQueries->invalidateRecipients($chunk);
        }
    }

    /** @param list<string> $ids */
    private function clearMain(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->deletionQueries->clearMain($chunk);
        }
    }

    /** @param array<string, array<string, mixed>> $rows */
    public function audit(DeletionPlan $plan, array $rows, AccountAuthority $actor, DateTimeImmutable $now): void
    {
        $audit = $this->operationLog;
        foreach ($plan->targets as $id => $version) {
            $audit->record(
                'publication.delete',
                'success',
                $now,
                $actor,
                Identity::fromString($id),
                resourceVersion: $version,
                accessVersion: (string) $rows[$id]['access_version'],
            );
        }
        foreach (array_keys($plan->parents + $plan->clearMain) as $id) {
            $version = (string) $this->deletionQueries->referenceVersion($rows, $id);
            $audit->record(
                'publication.delete_reference',
                'success',
                $now,
                $actor,
                Identity::fromString($id),
                resourceVersion: $version,
                accessVersion: (string) $rows[$id]['access_version'],
            );
        }
    }
}

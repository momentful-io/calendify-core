<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Publishing\Dto\DeletionPlan;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Deletion\DeletionAccess;
use Calendify\Core\Module\Publishing\Deletion\DeletionAccounts;
use Calendify\Core\Module\Publishing\Deletion\DeletionChanges;
use Calendify\Core\Module\Publishing\Deletion\DeletionReferences;
use Calendify\Core\Module\Publishing\Deletion\DeletionWorkflow;
use Calendify\Core\Module\Publishing\Persistence\DeletionQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Detach only this source's retained mappings, then use the ordinary deletion protocol.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ImportRetirement
{
    private DeletionWorkflow $deletions;
    private DeletionAccess $access;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private Persistence\ReferenceQueries $referenceQueries,
        private DeletionAccess $deletionAccess,
        private PublicationAccess $publicationAccess,
        private DeletionAccounts $deletionAccounts,
        private DeletionQueries $deletionQueries,
        private DeletionReferences $deletionReferences,
        private DeletionChanges $deletionChanges,
        private Persistence\IdentityQueries $identityQueries,
    ) {
        $this->access = $this->deletionAccess;
        $this->deletions = new DeletionWorkflow(
            clock: $clock,
            access: $this->access,
            publicationAccess: $this->publicationAccess,
            deletionAccounts: $this->deletionAccounts,
            deletionQueries: $this->deletionQueries,
            deletionReferences: $this->deletionReferences,
            deletionChanges: $this->deletionChanges,
        );
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /**
     * @param list<string> $targets
     *
     * @return list<Identity>
     */
    public function recipients(array $targets): array
    {
        return [] === $targets ? [] : $this->deletions->recipients($targets);
    }

    public function requireAccepted(?DeletionPlan $current, ?DeletionPlan $accepted): void
    {
        if ([$current?->targets, $current?->parents, $current?->clearMain] !== [
            $accepted?->targets,
            $accepted?->parents,
            $accepted?->clearMain,
        ]) {
            throw new OperationFailed('import.reconciliation_plan_changed');
        }
    }

    /** @param array<string, array<string, mixed>> $rows */
    public function requireTopology(?DeletionPlan $plan, array $rows, bool $held): void
    {
        if ($this->metadata($plan, $rows)['topology'] && !$held) {
            throw new OperationFailed('import.reconciliation_plan_changed');
        }
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return array{targets: list<string>, topology: bool}
     */
    public function metadata(?DeletionPlan $plan, array $rows): array
    {
        return null === $plan ? ['targets' => [], 'topology' => false]
            : ['targets' => $this->access->targets($plan, $rows), 'topology' => $this->access->topology($plan, $rows)];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, array<string, mixed>> $rows
     * @param list<Identity> $recipients
     */
    public function execute(
        array $source,
        AuthenticatedAccount $actor,
        ?DeletionPlan $plan,
        array $rows,
        array $recipients,
    ): void {
        if (null === $plan) {
            return;
        }
        $targets = $this->access->targets($plan, $rows);
        $this->referenceQueries->retireMappings($this->clock->now(), $source, $targets);
        $this->deletions->execute($actor, $plan, $recipients);
        $this->refresh($source, $plan, $rows);
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, array<string, mixed>> $rows
     */
    private function refresh(array $source, DeletionPlan $plan, array $rows): void
    {
        $mappings = new ImportMappings(connection: $this->connection, identityQueries: $this->identityQueries);
        foreach (array_keys($plan->parents + $plan->clearMain) as $uuid) {
            $internal = (string) $rows[$uuid]['id'];
            if (false === $this->referenceQueries->survivingMapping($source, $internal)) {
                continue;
            }
            $baseline = $mappings->baseline($source, $internal);
            $version = (string) $this->referenceQueries->survivingVersion($internal);
            $mappings->advance(
                $source,
                $internal,
                (string) $baseline['last_source_hash'],
                $version,
                null === $baseline['feed_uid'] ? null : (string) $baseline['feed_uid'],
            );
        }
    }
}

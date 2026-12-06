<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Setup;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\PreparationMaintenanceInterface;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Temporal\Value\Civil\CivilDate;
use Calendify\Core\Api\Temporal\Value\Preparation\MaintenanceAction;
use Calendify\Core\Api\Temporal\Value\Window\ViewerWindow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Calendar\Cache\CandidateCoverage;
use Calendify\Core\Module\Calendar\Freshness\ReadFreshness;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Calendar\Persistence\MaintenanceQueries;
use Calendify\Core\Module\Calendar\Preparation\CandidateOrderPreparation;
use Calendify\Core\Module\Calendar\Preparation\PreparationAudit;
use Calendify\Core\Module\Calendar\Read\CollectionReadMetadata;
use Calendify\Core\Module\Publishing\Persistence\SearchDocumentQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Time\LocalTimeResolver;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Privileged CLI composition using the ordinary definition/evaluator pipeline, with scoped recoverable barriers.
 * Configuration comes from the application; explicit maintenance controls retain the global guard.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PreparationMaintenance implements PreparationMaintenanceInterface
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private MaintenanceQueries $maintenanceQueries,
        private ReadFreshness $readFreshness,
        private CollectionReadMetadata $collectionReadMetadata,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private FreshnessQueries $freshnessQueries,
        private SearchDocumentQueries $searchDocumentQueries,
        private CandidateCoverage $candidateCoverage,
        private PreparationAudit $preparationAudit,
        private ?ReadPolicy $policies = null,
        private ReadLimits $readLimits = new ReadLimits(),
    ) {}

    /** @return array<string, mixed> Safe operator state only; never the integrity key or authored records. */
    public function status(): array
    {
        $row = $this->maintenanceQueries->configurationStatus();
        if (false === $row) {
            throw new OperationFailed(
                'installation.read_freshness_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $scopes = $this->maintenanceQueries->scopeStatus();

        $coreMaintenance = (bool) $this->maintenanceQueries->coreMaintenance();
        $policy = $this->policies ?? $this->readFreshness->configuration();
        $candidate = $this->candidateStatus();

        return [
            'policy' => $policy->freshness->value,
            'pagination' => $policy->pagination->value,
            'check_override' => $policy->checkOverride,
            'configuration_source' => 'calendify_core.read_policy',
            'candidate_availability' => $candidate,
            'classification_cache' => $this->collectionReadMetadata->mode()->value,
            'effective_guarantees' => $policy->checks->guarantees(),
            'core_maintenance' => $coreMaintenance,
            'maintenance' => $coreMaintenance || (bool) $row['maintenance'] || (int) ($scopes['active'] ?? 0) > 0,
            'last_reconciled_at' => $scopes['reconciled'] ?? $row['last_reconciled_at'],
            'last_failure_code' => (int) ($scopes['failed'] ?? 0) > 0 ? 'freshness.reconciliation_failed'
                : $row['last_failure_code'],
            'scoped_maintenance' => (int) ($scopes['active'] ?? 0),
            'scoped_failures' => (int) ($scopes['failed'] ?? 0),
        ];
    }

    /** Status remains available while the installation intentionally refuses temporal reads.
     * @return array<string,mixed>
     */
    private function candidateStatus(): array
    {
        try {
            return $this->transactionManager->run(fn(): array
                => $this->candidateCoverage->summary(
                    CandidateOrderPreparation::ordinaryWindow($this->clock->now()),
                ));
        } catch (DomainException $failure) {
            if (!\in_array(
                $failure->getMessage(),
                ['installation.incompatible_or_maintenance', 'time.data_upgrade_required'],
                true,
            )) {
                throw $failure;
            }

            return ['status' => 'unavailable', 'reason' => $failure->getMessage()];
        }
    }

    /** Release only the explicit global read barrier, preserving failed scoped reconciliation. */
    public function resume(): void
    {
        $this->reset(false);
    }

    private function reset(bool $maintenance): void
    {
        $this->transactionManager->run(function () use ($maintenance): void {
            $this->installationGuard->check();
            $state = $this->maintenanceQueries->lockConfiguration();
            if (false === $state) {
                throw new OperationFailed(
                    'installation.read_freshness_unavailable',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'installation.unavailable',
                );
            }
            if (!$maintenance && !(bool) $state['maintenance']) {
                return;
            }
            $this->maintenanceQueries->clearResetMetadata();
            $values = ['epoch' => random_bytes(16), 'maintenance' => $maintenance, 'last_failure_code' => null];
            $this->maintenanceQueries->resetConfiguration($values);
        });
    }

    /** A supplied root quiesces only affected reads. Omission is an explicit installation-wide barrier. */
    public function begin(?Identity $root = null): void
    {
        if (null === $root) {
            $this->reset(true);
        } else {
            $this->beginScope($root);
        }
    }

    /** @return array{string, string, string} Root, scoped epoch, configuration epoch */
    private function beginScope(Identity $root): array
    {
        return $this->transactionManager->run(function () use ($root): array {
            $this->installationGuard->check();
            $configuration = $this->maintenanceQueries->scopeConfigurationEpoch();
            $rootId = $this->maintenanceQueries->lockScopeRoot($root);
            if (false === $rootId || !\is_string($configuration)) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $epoch = random_bytes(16);
            $this->maintenanceQueries->beginScope($rootId, $epoch);

            return [(string) $rootId, $epoch, $configuration];
        });
    }

    public function principal(?Identity $id): ?AuthenticatedAccount
    {
        if (null === $id) {
            return null;
        }
        $version = $this->maintenanceQueries->activePrincipal($id);
        if (false === $version) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return new AuthenticatedAccount($id, (string) $version);
    }

    /** Bounded, resumable root keyset. Coverage is per completed root, not a global snapshot.
     * The caller persists the returned receipt/next cursor; a launch schedule is no assurance.
     *
     * @return array<string,mixed>
     */
    public function sweep(
        MaintenanceAction $action,
        OccurrenceQuery $query,
        int $limit = 1,
        ?Identity $after = null,
    ): array {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidInput('freshness.invalid_limit');
        }
        $this->requireMaintenanceConnection();
        $ids = $this->rootKeys($limit, $after);
        $more = \count($ids) > $limit;
        $results = [];
        foreach (\array_slice($ids, 0, $limit) as $raw) {
            $current = Identity::fromBytes((string) $raw);
            try {
                $result = $this->execute($action, $current, $query);
            } catch (Throwable) {
                return $this->incomplete($current, $after, \count($results));
            }
            $results[] = $result;
            $after = $current;
        }

        return $this->sweepReceipt($results, $more, $after);
    }

    private function requireMaintenanceConnection(): void
    {
        if (!$this->connection instanceof ReaderConnection) {
            throw new LogicException('sql.reader_connection_required');
        }
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('freshness.external_transaction_forbidden');
        }
    }

    /** @return list<mixed> */
    private function rootKeys(int $limit, ?Identity $after): array
    {
        return $this->maintenanceQueries->rootKeys($limit, $after);
    }

    /** Shared privileged operation, independent of CLI/scheduling. Check performs no DML.
     * @return array<string,mixed>
     */
    public function execute(
        MaintenanceAction $action,
        Identity $root,
        OccurrenceQuery $query,
        ?AuthenticatedAccount $actor = null,
    ): array {
        $this->requireMaintenanceConnection();
        $window = $this->window($query);
        $lock = 'calendify:freshness:' . substr(hash('sha256', $this->connection->getDatabase() . ':' . $root), 0, 40);
        if (1 !== (int) $this->maintenanceQueries->acquireLease($lock)) {
            throw new OperationFailed('freshness.operation_in_progress');
        }
        $scope = null;
        try {
            if (MaintenanceAction::Check !== $action) {
                $scope = $this->beginScope($root);
            }
            $result = $this->audit($action, $root, $window, $actor);
            if (null !== $scope && !$this->outcome($scope[0], $scope[1], $scope[2], null)) {
                throw new OperationFailed('freshness.operation_superseded');
            }

            return $this->receipt($action, $query, $result);
        } catch (Throwable $failure) {
            if (null !== $scope) {
                $this->outcome($scope[0], $scope[1], $scope[2], 'freshness.reconciliation_failed');
            }
            if ($failure instanceof InvalidArgumentException) {
                throw new OperationFailed('freshness.invalid_source');
            }
            throw $failure;
        } finally {
            $this->maintenanceQueries->releaseLease($lock);
        }
    }

    private function window(OccurrenceQuery $query): ViewerWindow
    {
        if (null !== $query->after) {
            throw new InvalidInput('freshness.continuation_not_supported');
        }

        return ViewerWindow::create(
            CivilDate::fromString($query->dateFrom),
            CivilDate::fromString($query->dateUntil),
            (new LocalTimeResolver())->timezone($query->timezone),
            $this->readLimits->maxWindowDays,
        );
    }

    /** @return array<string,mixed> */
    private function audit(
        MaintenanceAction $action,
        Identity $root,
        ViewerWindow $window,
        ?AuthenticatedAccount $actor,
    ): array {
        return $this->transactionManager->run(function () use ($action, $root, $window, $actor): array {
            $this->installationGuard->check();
            if (null !== $actor) {
                $this->currentAccount->read($actor);
            }
            $state = $this->readFreshness->forMaintenance($this->policies);
            $rootId = $this->maintenanceQueries->auditRoot($root);
            if (false === $rootId) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $time = $this->installationGuard->checkTemporal();
            $result = $this->preparationAudit->run((string) $rootId, $window->evaluation, $action, $state, $time);
            if ($time !== $this->installationGuard->checkTemporal()) {
                throw new OperationFailed('time.data_changed_during_resolution');
            }

            return $result;
        });
    }

    private function outcome(string $root, string $epoch, string $configuration, ?string $failure): bool
    {
        return $this->transactionManager->run(function () use ($root, $epoch, $configuration, $failure): bool {
            $current = $this->maintenanceQueries->outcomeConfigurationEpoch();
            $scoped = $this->maintenanceQueries->outcomeScopeEpoch($root);
            if (!\is_string($current) || !hash_equals($configuration, $current) || !\is_string($scoped)
                || !hash_equals(
                    $epoch,
                    $scoped,
                )) {
                return false;
            }
            $values = ['maintenance' => null !== $failure, 'last_failure_code' => $failure];
            if (null === $failure) {
                $values['last_reconciled_at'] = $this->clock
                    ->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            }
            $this->maintenanceQueries->scopeOutcome($values, $root);

            return true;
        });
    }

    /** @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function receipt(MaintenanceAction $action, OccurrenceQuery $query, array $result): array
    {
        $status = match ($action) {
            MaintenanceAction::Check => $result['clean'] ? 'verified' : 'discrepancy',
            MaintenanceAction::Rebuild => 'rebuilt',
            MaintenanceAction::Repair => 'repaired',
        };

        return [
            'status' => $status,
            'prepared' => $result['candidate_ready'],
            'action' => $action->value,
            'window_from' => $query->dateFrom,
            'window_until' => $query->dateUntil,
            'timezone' => $query->timezone,
        ] + $result;
    }

    /** @return array<string,mixed> */
    private function incomplete(Identity $failed, ?Identity $after, int $completed): array
    {
        return [
            'status' => 'incomplete',
            'complete' => false,
            'clean' => false,
            'completed_roots' => $completed,
            'next' => null === $after ? null : (string) $after,
            'failed_root' => (string) $failed,
            'retry_failed_root' => true,
            'code' => 'freshness.scope_failed',
            'coverage' => 'completed roots only; failed root not covered',
        ];
    }

    /** @param list<array<string,mixed>> $results
     * @return array<string,mixed>
     */
    private function sweepReceipt(array $results, bool $more, ?Identity $after): array
    {
        $clean = [] === array_filter($results, static fn(array $result): bool => !$result['clean']);

        return [
            'status' => $more ? 'partial' : ($clean ? 'verified' : 'discrepancy'),
            'complete' => !$more,
            'clean' => $clean,
            'completed_roots' => \count($results),
            'next' => $more && null !== $after ? (string) $after : null,
            'coverage' => 'current root UUID keyset; each root independently checked; new earlier roots await the next sweep',
        ];
    }

    public function searchDocuments(MaintenanceAction $action, int $limit = 100, ?Identity $after = null): array
    {
        $this->requireMaintenanceConnection();
        if ($limit < 1 || $limit > 500) {
            throw new InvalidInput('freshness.invalid_limit');
        }

        return $this->transactionManager->run(function () use ($action, $limit, $after): array {
            $this->installationGuard->check();
            $state = $this->freshnessQueries->freshnessState();
            if (false === $state || (MaintenanceAction::Check !== $action && !(bool) $state['maintenance'])) {
                throw new OperationFailed('search.global_maintenance_required');
            }
            $rows = $this->maintenanceQueries->searchPublications($limit, $after, MaintenanceAction::Check !== $action);
            $more = \count($rows) > $limit;
            $rows = \array_slice($rows, 0, $limit);
            $before = $current = ['clean' => true, 'expected' => 0, 'stored' => 0, 'different' => 0];
            if ([] !== $rows) {
                $store = $this->searchDocumentQueries;
                $ids = array_map(strval(...), array_column($rows, 'id'));
                $before = $current = $store->verifyMany($ids, titleDocuments: true);
                if ($action->shouldWrite(!$before['clean'])) {
                    $store->rebuildMany($ids);
                    $current = $store->verifyMany($ids, titleDocuments: true);
                }
                $after = Identity::fromBytes((string) $rows[array_key_last($rows)]['public_uuid']);
            }

            return [
                'action' => $action->value,
                'processed' => \count($rows),
                'before' => $before,
                'after' => $current,
                'clean' => $current['clean'],
                'complete' => true,
                'hasMore' => $more,
                'nextCursor' => $more ? (string) $after : null,
            ];
        });
    }
}

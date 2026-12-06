<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Setup;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Operations\TimeDataUpgradeInterface;
use Calendify\Core\Api\Temporal\Value\Civil\FoldPolicy;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Time\FixedRuleProvider;
use Calendify\Core\Module\Accounts\Authentication\AccountKeys;
use Calendify\Core\Module\Operations\Persistence\TimeUpgradeQueries;
use Calendify\Core\Module\Publishing\Time\CollectionPeriods;
use Calendify\Core\Module\Publishing\Time\SeriesDefinitions;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Module\Time\SeriesEvaluator;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\Persistence\InstallationQueries;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Time\TimeDataVersion;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;

/** Privileged bounded transition of Core-owned normalized bounds from authored local values.
 * Global maintenance remains until every source rule was covered under one target environment.
 * No worker/DDL is required to start or resume. Unknown stored native provider bounds fail closed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class TimeDataUpgrade implements TimeDataUpgradeInterface
{
    public function __construct(
        private SeriesEvaluator $seriesEvaluator,
        private SeriesDefinitions $seriesDefinitions,
        private Connection $connection,
        private ClockInterface $clock,
        private RuleRegistry $providers,
        private SchemaMigrations $schemaMigrations,
        private TimeUpgradeQueries $timeUpgradeQueries,
        private Transactions $transactionManager,
        private OperationLog $operationLog,
        private CollectionPeriods $collectionPeriods,
    ) {}

    /** Begin or explicitly restart from authored values. Never clears unrelated maintenance.
     * @return array<string,mixed>
     */
    public function start(bool $restart = false): array
    {
        return $this->lease(function () use ($restart): array {
            $this->transactionManager->run(function () use ($restart): void {
                $row = $this->installation();
                $target = (new TimeDataVersion())->current();
                if (null !== $row['time_upgrade_target'] && !$restart) {
                    if ($target !== $row['time_upgrade_target']) {
                        throw new OperationFailed('time.upgrade_target_changed');
                    }

                    return;
                }
                if ((bool) $row['maintenance'] && null === $row['time_upgrade_target']) {
                    throw new OperationFailed('time.unrelated_maintenance');
                }
                if ($target === $row['time_data_version'] && null === $row['time_upgrade_target']) {
                    return;
                }
                $this->timeUpgradeQueries->begin($target, $row);
                $this->operationLog->record('time_data.upgrade_started', 'success', $this->clock->now());
            });

            return $this->status();
        });
    }

    /** @param Closure():array<string,mixed> $work
     * @return array<string,mixed>
     */
    private function lease(Closure $work): array
    {
        $connection = $this->reader();
        $key = 'calendify:time-data:' . substr(hash('sha256', (string) $connection->getDatabase()), 0, 40);
        if (1 !== (int) $this->timeUpgradeQueries->acquireLease($key)) {
            throw new OperationFailed('time.upgrade_in_progress');
        }
        try {
            return $work();
        } finally {
            $this->timeUpgradeQueries->releaseLease($key);
        }
    }

    private function reader(): ReaderConnection
    {
        if (!$this->connection instanceof ReaderConnection || $this->connection->isTransactionActive()) {
            throw new LogicException('time.upgrade_requires_owned_reader_transaction');
        }

        return $this->connection;
    }

    /** @return array<string,mixed> */
    private function installation(): array
    {
        $this->schemaMigrations->assertCurrent();
        $row = $this->timeUpgradeQueries->lockInstallation();
        if (false === $row || InstallationQueries::STORAGE_CONTRACT !== $row['storage_contract']
            || $row['normalization_policy'] !== (new AccountKeys())->policyIdentifier()) {
            throw new OperationFailed(
                'installation.incompatible_or_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }

        return $row;
    }

    /** @return array<string,mixed> Public runtime versions and safe progress, never source rows. */
    public function status(): array
    {
        $this->schemaMigrations->assertCurrent();
        $row = $this->timeUpgradeQueries->status();
        if (false === $row) {
            throw new OperationFailed(
                'installation.incompatible_or_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $current = (new TimeDataVersion())->current();
        $complete = null === $row['time_upgrade_target'] && $current === $row['time_data_version']
            && !(bool) $row['maintenance'];

        return [
            'status' => $complete ? 'current' : 'pending',
            'complete' => $complete,
            'stored_version' => (string) $row['time_data_version'],
            'runtime_version' => $current,
            'target_version' => $row['time_upgrade_target'],
            'maintenance' => (bool) $row['maintenance'],
            'after_rule' => (string) $row['time_upgrade_after'],
            'checked_rules' => (int) $row['time_upgrade_checked'],
            'changed_rules' => (int) $row['time_upgrade_changed'],
            'last_failure_code' => $row['time_upgrade_failure'],
        ];
    }

    /** One atomic source batch and durable cursor. A failed batch leaves prior progress intact.
     * @return array<string,mixed>
     */
    public function advance(int $limit = 100): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidInput('time.invalid_upgrade_limit');
        }

        return $this->lease(function () use ($limit): array {
            $epoch = null;
            try {
                $this->reader();
                (function () use ($limit, &$epoch): void {
                    $this->transactionManager->run(function () use ($limit, &$epoch): void {
                        $this->batch($limit, $epoch);
                    });
                })();
            } catch (Throwable $failure) {
                $this->failure($epoch, $failure);
                throw $failure;
            }

            return $this->status();
        });
    }

    /** The source mutations and durable checkpoint commit as one batch. */
    private function batch(int $limit, ?string &$epoch): void
    {
        $row = $this->installation();
        $target = (new TimeDataVersion())->current();
        if (null === $row['time_upgrade_target'] && $target === $row['time_data_version']
            && !(bool) $row['maintenance']) {
            return;
        }
        $this->requirePending($row, $target);
        $epoch = (string) $row['time_upgrade_epoch'];
        $sizes = $this->timeUpgradeQueries->batchSizes($row, $limit);
        $more = \count($sizes) > $limit;
        $ids = array_map(static fn(array $size): string => (string) $size['id'], \array_slice($sizes, 0, $limit));
        $changed = $this->rebase($ids, $sizes, $target);
        if ($target !== (new TimeDataVersion())->current()) {
            throw new OperationFailed('time.upgrade_target_changed');
        }
        $values = [
            'time_upgrade_after' => [] === $ids ? $row['time_upgrade_after'] : $ids[\count($ids) - 1],
            'time_upgrade_checked' => (int) $row['time_upgrade_checked'] + \count($ids),
            'time_upgrade_changed' => (int) $row['time_upgrade_changed'] + $changed,
            'time_upgrade_failure' => null,
        ];
        if (!$more) {
            $values += [
                'time_data_version' => $target,
                'time_upgrade_target' => null,
                'time_upgrade_from' => null,
                'time_upgrade_epoch' => null,
                'maintenance' => false,
            ];
            $this->operationLog->record('time_data.upgrade_completed', 'success', $this->clock->now());
        }
        $this->timeUpgradeQueries->advance($values);
    }

    /** @param array<string,mixed> $row */
    private function requirePending(array $row, string $target): void
    {
        if (!(bool) $row['maintenance'] || null === $row['time_upgrade_target']
            || !\is_string(
                $row['time_upgrade_epoch'],
            )) {
            throw new OperationFailed('time.upgrade_not_started');
        }
        if ($target !== $row['time_upgrade_target'] || $row['time_data_version'] !== $row['time_upgrade_from']) {
            throw new OperationFailed('time.upgrade_target_changed');
        }
    }

    /** @param list<string> $ids
     * @param list<array<string,mixed>> $sizes
     */
    private function rebase(array $ids, array $sizes, string $target): int
    {
        if ([] === $ids) {
            return 0;
        }
        foreach (\array_slice($sizes, 0, \count($ids)) as $size) {
            if ((int) $size['parameter_bytes'] > 65536) {
                throw new InvalidInput('time.parameters_too_large');
            }
        }
        $rows = $this->timeUpgradeQueries->rebaseRows($ids);
        if (\count($rows) !== \count($ids)) {
            throw new OperationFailed('time.upgrade_source_incomplete');
        }
        $contents = [];
        $changed = 0;
        foreach ($rows as $row) {
            $columns = $this->columns($row, $target);
            if ([] !== $columns && $this->different($row, $columns)) {
                $this->timeUpgradeQueries->rebaseRule($columns, $row);
                $this->timeUpgradeQueries->advanceRule($row);
                $contents[(string) $row['content_id']] = true;
                ++$changed;
            }
        }
        if ([] !== $contents) {
            $this->timeUpgradeQueries->advanceOwners($this->clock->now(), $contents);
        }
        $this->timeUpgradeQueries->removeCoverage($ids);
        $this->timeUpgradeQueries->removeOccurrences($ids);
        $this->collectionPeriods->changed(
            array_values(array_unique(array_map(static fn(array $rule): string => (string) $rule['content_id'], $rows))),
        );

        return $changed;
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function columns(array $row, string $target): array
    {
        if (FixedRuleProvider::KEY !== $row['provider_key']) {
            if (null !== $row['start_utc'] || null !== $row['end_utc']) {
                throw new OperationFailed('time.provider_upgrade_unavailable');
            }

            return []; // No stored native bounds; environment-bound reads invalidate their coverage.
        }
        $this->providers->requireFixedReader();
        $normalizer = $this->seriesDefinitions;
        $rule = $normalizer->ruleInput(
            Identity::fromBytes((string) $row['content_uuid']),
            Identity::fromBytes((string) $row['public_uuid']),
            $row,
        );
        $evaluator = $this->seriesEvaluator;
        $evaluator->validate($rule);
        $evaluator->prepare($rule);
        $time = 'zoned' === $row['shape']
            ? FixedTimeDefinition::zoned(
                str_replace(' ', 'T', (string) $row['local_start']),
                null === $row['local_end'] ? null : str_replace(' ', 'T', (string) $row['local_end']),
                (string) $row['timezone'],
                FoldPolicy::from((string) $row['fold_policy']),
                FoldPolicy::from((string) $row['end_fold_policy']),
                (string) $row['duration_mode'],
            )
            : FixedTimeDefinition::date(
                (string) $row['start_date'],
                null === $row['end_date'] ? null : (string) $row['end_date'],
                'unknown' === $row['shape'],
            );
        $columns = $time->columns();

        return [
            'start_utc' => $columns['start_utc'] ?? null,
            'end_utc' => $columns['end_utc'] ?? null,
            'temporal_digest' => $time->digest($target),
        ];
    }

    /** @param array<string,mixed> $row
     * @param array<string,mixed> $columns
     */
    private function different(array $row, array $columns): bool
    {
        foreach ($columns as $key => $value) {
            if ($row[$key] !== $value) {
                return true;
            }
        }

        return false;
    }

    private function failure(?string $epoch, Throwable $failure): void
    {
        if (null === $epoch) {
            return;
        }
        $this->transactionManager->run(function () use ($epoch, $failure): void {
            $current = $this->timeUpgradeQueries->failureEpoch();
            if (\is_string($current) && hash_equals($epoch, $current)) {
                $this->timeUpgradeQueries->failureCode(TimeUpgradeFailure::code($failure));
            }
        });
    }
}

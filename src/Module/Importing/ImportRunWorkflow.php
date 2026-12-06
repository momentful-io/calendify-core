<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Shared\Log\OperationLog;
use Closure;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Current status uses nonlocking admission and ordinary SELECTs. Mutations use the current locked guard and one outer write transaction.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ImportRunWorkflow
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private Persistence\RunQueries $runQueries,
        private ImportSourceWorkflow $importSourceWorkflow,
        private OperationLog $operationLog,
    ) {}

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /** @param array<string, mixed> $source */
    public function begin(array $source, Identity $run, string $version, ImportPlan $plan): ImportRunView
    {
        $existing = $this->find($run, $source);
        if (false !== $existing) {
            $checkpoint = $this->checkpoint($existing, $source);
            $checkpoint->requirePlan((string) $source['format_key'], $plan);
            if ($checkpoint->data['initialSourceVersion'] !== $version) {
                throw new OperationFailed('import.run_conflict');
            }

            return $this->view($run, $existing, $checkpoint);
        }
        if ($version !== (string) $source['version']) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $checkpoint = ImportRunCheckpoint::initial((string) $source['format_key'], $plan, $version);
        $this->runQueries->insertRun($run, $source, $plan, $checkpoint->encode(), $this->clock->now());
        $this->operationLog->record('import.run_begin', 'success', $this->clock->now(), $source['authority'], $run);

        return $this->view($run, ['state' => 'running'], $checkpoint);
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>|false
     */
    private function find(Identity $run, array $source): array|false
    {
        return $this->runQueries->find($run, $source);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $source
     */
    private function checkpoint(array $row, array $source): ImportRunCheckpoint
    {
        $checkpoint = ImportRunCheckpoint::decode((string) $row['checkpoint']);
        if ($row['source_key'] !== $source['source_key'] || $checkpoint->data['importerKey'] !== $source['format_key']
            || $checkpoint->data['manifestHash'] !== bin2hex((string) $row['manifest_hash'])) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
        $this->lifecycle($row, $checkpoint);

        return $checkpoint;
    }

    /** @param array<string, mixed> $row */
    private function lifecycle(array $row, ImportRunCheckpoint $checkpoint): void
    {
        if (!\in_array($row['state'], ['running', 'complete', 'failed'], true)
            || ('running' === $row['state']) !== (null === $row['finished_at'])) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
        if ('complete' === $row['state']
            && (!$checkpoint->data['inputComplete']
                || $checkpoint->data['nextGraph'] !== $checkpoint->data['graphCount'])) {
            throw new OperationFailed('import.invalid_checkpoint');
        }
    }

    /** @param array<string, mixed> $row */
    private function view(Identity $run, array $row, ImportRunCheckpoint $checkpoint): ImportRunView
    {
        $data = $checkpoint->data;

        return new ImportRunView(
            $run,
            $data['nextGraph'],
            $data['graphCount'],
            $data['sourceVersion'],
            (string) $row['state'],
            $data['inputComplete'],
            $data['continuation'],
            $data['warnings'] ?? [],
        );
    }

    /** @param array<string, mixed> $source */
    public function current(array $source, Identity $run): ImportRunView
    {
        $row = $this->runQueries->current($run, $source)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );

        return $this->view($run, $row, $this->checkpoint($row, $source));
    }

    /** One complete chosen block, source revision and cursor share the caller's transaction.
     * @param array<string,mixed> $source
     * @param positive-int $maximum
     * @param Closure(list<ImportGraph>):array<string,array{changed:bool,warnings:list<string>}> $writeGraphs
     */
    public function advanceBatch(
        array $source,
        Identity $run,
        int $expected,
        ImportPlan $plan,
        int $maximum,
        Closure $writeGraphs,
    ): ImportRunView {
        [$row, $checkpoint] = $this->running($source, $run, $plan);
        if ($expected !== $checkpoint->data['nextGraph']) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $count = min($maximum, $checkpoint->data['graphCount'] - $expected);
        if (0 === $count) {
            return $this->view($run, $row, $checkpoint);
        }
        $writes = $writeGraphs(array_slice($plan->batch->graphs, $expected, $count));
        $changed = [] !== array_filter($writes, static fn(array $write): bool => $write['changed']);
        $warnings = array_values(array_unique(array_merge(...array_column($writes, 'warnings'))));
        $version = $changed ? ($this->importSourceWorkflow)->advance($source, $this->clock->now())
            : (string) $source['version'];

        return $this->saveAdvance($source, $run, $row, $checkpoint->advanced($version, $warnings, $count), $warnings);
    }

    /** @param array<string,mixed> $source
     * @return array{array<string,mixed>,ImportRunCheckpoint}
     */
    private function running(array $source, Identity $run, ImportPlan $plan): array
    {
        $row = $this->find($run, $source)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $checkpoint = $this->checkpoint($row, $source);
        $checkpoint->requirePlan((string) $source['format_key'], $plan);
        $checkpoint->requireCurrentSource($source);
        if ('running' !== $row['state']) {
            throw new OperationFailed('import.run_not_running');
        }

        return [$row, $checkpoint];
    }

    /**
     * @param array<string, mixed> $source
     * @param Closure(int): array{id:Identity,version:string,changed:bool,warnings:list<string>} $writeGraph Core graph write at the checked cursor; returns whether the source changed
     */
    public function advance(
        array $source,
        Identity $run,
        int $expected,
        ImportPlan $plan,
        Closure $writeGraph,
    ): ImportRunView {
        [$row, $checkpoint] = $this->running($source, $run, $plan);
        $next = $checkpoint->data['nextGraph'];
        if ($expected + 1 === $next) {
            return $this->view($run, $row, $checkpoint);
        }
        if ($expected !== $next || !isset($plan->batch->graphs[$next])) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
        $result = $writeGraph($next);
        $version = $result['changed'] ? ($this->importSourceWorkflow)->advance($source, $this->clock->now())
            : (string) $source['version'];
        $checkpoint = $checkpoint->advanced($version, $result['warnings']);

        return $this->saveAdvance($source, $run, $row, $checkpoint, $result['warnings']);
    }

    /** @param array<string,mixed> $source
     * @param array<string,mixed> $row
     * @param list<string> $warnings
     */
    private function saveAdvance(
        array $source,
        Identity $run,
        array $row,
        ImportRunCheckpoint $checkpoint,
        array $warnings,
    ): ImportRunView {
        $this->runQueries->advanceRun($checkpoint->encode(), $row);
        $this->operationLog->record(
            'import.run_advance',
            'success',
            $this->clock->now(),
            $source['authority'],
            $run,
            reason: \in_array('visibility.inheritance_skipped', $warnings, true) ? 'visibility.inheritance_skipped'
            : null,
        );

        return $this->view($run, $row, $checkpoint);
    }

    /**
     * @param array<string, mixed> $source
     * @param Closure(): void $reconcile Only Core's checked retirement/deletion work, in this transaction
     */
    public function finish(array $source, Identity $run, ImportPlan $plan, Closure $reconcile): ImportRunView
    {
        $replay = $this->completion($source, $run, $plan);
        if (null !== $replay) {
            return $replay;
        }
        $row = $this->find($run, $source)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $checkpoint = $this->checkpoint($row, $source);
        $reconcile();
        $now = $this->clock->now();
        $version = $this->importSourceWorkflow->advance($source, $now);
        $timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->runQueries->completeSource($plan, $timestamp, $source);
        $checkpoint = $checkpoint->withSourceVersion($version);
        $this->runQueries->completeRun($checkpoint->encode(), $timestamp, $row);
        $this->operationLog->record('import.run_complete', 'success', $now, $source['authority'], $run);

        return $this->view($run, ['state' => 'complete'], $checkpoint);
    }

    /** @param array<string, mixed> $source */
    public function completion(array $source, Identity $run, ImportPlan $plan): ?ImportRunView
    {
        $row = $this->find($run, $source)
            ?: throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        $checkpoint = $this->checkpoint($row, $source);
        $checkpoint->requirePlan((string) $source['format_key'], $plan);
        if ('complete' === $row['state']) {
            return $this->view($run, $row, $checkpoint);
        }
        $checkpoint->requireCurrentSource($source);
        if ('running' !== $row['state']) {
            throw new OperationFailed('import.run_not_running');
        }
        if (!$checkpoint->data['inputComplete']) {
            throw new OperationFailed('import.acquisition_incomplete');
        }
        if ($checkpoint->data['nextGraph'] !== $checkpoint->data['graphCount']) {
            throw new OperationFailed('import.run_incomplete');
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Operations\Dto\ImportRunView;
use Calendify\Core\Api\Operations\Importing\RunsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Doctrine\DBAL\Connection;

/** Durable complete-graph progress. Reconciliation/source completion is a separate operation.
 * @internal
 */
final readonly class ImportRuns implements RunsInterface
{
    public function __construct(
        Connection $connection,
        private ImportInputs $inputs,
        private ImportRunWorkflow $workflow,
        private ImportGraphWorkflow $graphs,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
    ) {
        if (!$inputs->usesConnection($connection) || !$workflow->usesConnection($connection)
            || !$graphs->usesConnection($connection)) {
            throw new InvalidInput('import.connection_mismatch');
        }
    }

    public function begin(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        string $expectedVersion,
        BoundedDocument $document,
    ): ImportRunView {
        $plan = $this->inputs->prepare($actor, $source, $document);

        return $this->transactionManager->run(
            function () use ($actor, $source, $run, $expectedVersion, $plan): ImportRunView {
                $row = $this->importSourceWorkflow->lock($actor, $source);

                return $this->workflow->begin($row, $run, $expectedVersion, $plan);
            },
        );
    }

    /** Status is recorded progress, not a claim that another operation has not changed the source. */
    public function current(AuthenticatedAccount $actor, Identity $source, Identity $run): ImportRunView
    {
        return $this->transactionManager->read(
            fn(): ImportRunView => $this->workflow->current($this->importSourceWorkflow->read($actor, $source), $run),
        );
    }

    /** Default independent commits; explicit atomic mode shares one complete-block transaction. */
    public function advance(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        int $expectedNextGraph,
        BoundedDocument $document,
        int $maxGraphs = 1,
        bool $atomic = false,
    ): ImportRunView {
        if ($expectedNextGraph < 0 || $expectedNextGraph > 10000 || $maxGraphs < 1 || $maxGraphs > 10000) {
            throw new InvalidInput('import.invalid_cursor_or_batch');
        }
        $plan = $this->inputs->prepare($actor, $source, $document);
        $operation = $atomic
            ? fn(): ImportRunView => $this->advanceAtomic($actor, $source, $run, $expectedNextGraph, $plan, $maxGraphs)
            : fn(): ImportRunView => $this->advancePlan($actor, $source, $run, $expectedNextGraph, $plan, $maxGraphs);

        return $this->graphs->withTopology($plan->batch->graphs, $operation);
    }

    /** @param positive-int $maxGraphs */
    private function advanceAtomic(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        int $expectedNextGraph,
        ImportPlan $plan,
        int $maxGraphs,
    ): ImportRunView {
        return $this->transactionManager->run(
            function () use ($actor, $source, $run, $expectedNextGraph, $plan, $maxGraphs): ImportRunView {
                $row = $this->importSourceWorkflow->lock($actor, $source);

                return $this->workflow->advanceBatch(
                    $row,
                    $run,
                    $expectedNextGraph,
                    $plan,
                    $maxGraphs,
                    fn(array $batch): array => $this->graphs->applyAtomic($actor, $source, $row, $batch),
                );
            },
        );
    }

    /** @param positive-int $maxGraphs */
    private function advancePlan(
        AuthenticatedAccount $actor,
        Identity $source,
        Identity $run,
        int $expectedNextGraph,
        ImportPlan $plan,
        int $maxGraphs,
    ): ImportRunView {
        for ($count = 0; $count < $maxGraphs; ++$count) {
            $result = $this->transactionManager->run(
                function () use ($actor, $source, $run, $expectedNextGraph, $plan): ImportRunView {
                    $row = $this->importSourceWorkflow->lock($actor, $source);

                    return $this->workflow->advance(
                        $row,
                        $run,
                        $expectedNextGraph,
                        $plan,
                        fn(int $index): array => $this->graphs->apply(
                            $actor,
                            $source,
                            $row,
                            $plan->batch->graphs[$index],
                        ),
                    );
                },
            );
            if ($result->nextGraph === $result->graphCount) {
                return $result;
            }
            $expectedNextGraph = $result->nextGraph;
        }

        return $result;
    }
}

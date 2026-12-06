<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportDocumentResult;
use Calendify\Core\Api\Operations\Dto\ImportResult;
use Calendify\Core\Api\Operations\Importing\GraphsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ImportGraph;
use Calendify\Core\Module\Publishing\Persistence\PublicationQueries;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Psr\Clock\ClockInterface;

/** Apply typed publication graphs with current authority and atomic inheritance maintenance.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportGraphs implements GraphsInterface
{
    public function __construct(
        private ImportGraphWorkflow $workflow,
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
        private PublicationQueries $publicationQueries,
    ) {}

    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        ImportGraph $graph,
    ): ImportResult {
        $operation = fn(): ImportResult => $this->transactionManager->run(
            function () use ($actor, $source, $sourceVersion, $graph): ImportResult {
                $sources = $this->importSourceWorkflow;
                $row = $sources->lock($actor, $source);
                if ((string) $row['version'] !== $sourceVersion) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $result = $this->workflow->apply($actor, $source, $row, $graph);
                $version = $result['changed'] ? $sources->advance($row, $this->clock->now()) : (string) $row['version'];

                return new ImportResult(
                    $result['id'],
                    $result['version'],
                    $version,
                    $result['changed'],
                    $result['warnings'],
                );
            },
        );

        return $this->withTopology($actor, $source, $sourceVersion, [$graph], $operation);
    }

    /** Canonical creation uses the existing installation topology guard; ordinary leaf imports do not.
     * @template T
     *
     * @param list<ImportGraph> $graphs
     * @param callable():T $operation
     *
     * @return T
     */
    private function withTopology(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        array $graphs,
        callable $operation,
    ): mixed {
        $workflow = $this->workflow;
        $canonical = $workflow->requiresTopology($graphs);
        if (!$canonical) {
            return $operation();
        }
        // Reject current source denials/stale input before waiting; all checks repeat under the guard.
        $this->transactionManager->run(function () use ($actor, $source, $sourceVersion): void {
            $row = $this->importSourceWorkflow->lock($actor, $source);
            if ((string) $row['version'] !== $sourceVersion) {
                throw new OperationFailed(
                    'write.precondition_failed',
                    failureKind: FailureKind::Precondition,
                    failureCode: 'write.precondition_failed',
                );
            }
        });

        return $workflow->withTopology($graphs, $operation);
    }

    /** One caller-declared publication unit, such as a programme plus its entries.
     * @param array<array-key,mixed> $graphs
     */
    public function applyAtomic(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        array $graphs,
    ): ImportDocumentResult {
        $this->validateGroup($source, $graphs);

        $operation = fn(): ImportDocumentResult => $this->transactionManager->run(
            function () use ($actor, $source, $sourceVersion, $graphs): ImportDocumentResult {
                $sources = $this->importSourceWorkflow;
                $row = $sources->lock($actor, $source);
                if ((string) $row['version'] !== $sourceVersion) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $workflow = $this->workflow;
                $writes = $workflow->applyAtomic($actor, $source, $row, $graphs);
                $changed = [] !== array_filter($writes, static fn(array $write): bool => $write['changed']);
                $version = $changed ? $sources->advance($row, $this->clock->now()) : (string) $row['version'];
                $versions = $this->finalVersions(array_column($writes, 'id'));
                $items = [];
                foreach ($writes as $key => $write) {
                    $items[] = new ImportResult(
                        $write['id'],
                        $versions[$key],
                        $version,
                        $write['changed'],
                        $write['warnings'],
                    );
                }

                return new ImportDocumentResult($items, $version, true, null);
            },
        );

        return $this->withTopology($actor, $source, $sourceVersion, $graphs, $operation);
    }

    /** @param array<array-key,mixed> $graphs
     * @phpstan-assert non-empty-list<ImportGraph> $graphs
     */
    private function validateGroup(Identity $source, array $graphs): void
    {
        if (!array_is_list($graphs) || [] === $graphs || \count($graphs) > 10000) {
            throw new InvalidInput('import.graph_bounds');
        }
        $keys = [];
        foreach ($graphs as $graph) {
            if (!$graph instanceof ImportGraph) {
                throw new InvalidInput('import.invalid_graph');
            }
            $key = $graph->item->key->document($source);
            if (isset($keys[$key])) {
                throw new InvalidInput('import.duplicate_graph_key');
            }
            $keys[$key] = true;
        }
    }

    /** Parents may have advanced after their own graph; acknowledge the final committed unit state.
     * @param list<Identity> $ids
     *
     * @return array<string,string>
     */
    private function finalVersions(array $ids): array
    {
        $versions = [];
        $store = $this->publicationQueries;
        foreach (array_chunk($ids, 100) as $batch) {
            foreach (
                $store->readMetadata(array_map(static fn(Identity $id): string => $id->bytes(), $batch),
                    false,
                    true) as $row
            ) {
                $versions[(string) Identity::fromBytes((string) $row['public_uuid'])] = (string) $row['version'];
            }
        }

        return $versions;
    }

    /** Public machine schemas only; provider callbacks and current actions run inside apply. */
    public function validatePayload(ImportGraph $graph): void
    {
        $this->workflow->validatePayload($graph);
    }
}

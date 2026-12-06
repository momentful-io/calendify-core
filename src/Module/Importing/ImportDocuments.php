<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportDocumentResult;
use Calendify\Core\Api\Operations\Importing\DocumentsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Calendify\Core\Orchestration\TransactionManager as Transactions;

/** Acquire/parse outside locks, then apply complete graphs with current source CAS.
 * @internal
 */
final readonly class ImportDocuments implements DocumentsInterface
{
    public function __construct(
        private ImporterRegistry $parsers,
        private ImportGraphs $graphs,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
    ) {}

    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $expectedVersion,
        BoundedDocument $document,
    ): ImportDocumentResult {
        $scope = $this->transactionManager->run(function () use ($actor, $source, $expectedVersion): SourceScope {
            $row = $this->importSourceWorkflow->lock($actor, $source);
            if ((string) $row['version'] !== $expectedVersion) {
                throw new OperationFailed(
                    'write.precondition_failed',
                    failureKind: FailureKind::Precondition,
                    failureCode: 'write.precondition_failed',
                );
            }

            return new SourceScope(
                $source,
                Identity::fromBytes((string) $row['publisher_uuid']),
                (string) $row['source_key'],
                (string) $row['format_key'],
            );
        });
        $batch = (new ImportPreparation($this->parsers))->prepare(
            $document,
            $scope,
            $this->graphs->validatePayload(...),
        )->batch;
        $results = [];
        foreach ($batch->graphs as $graph) {
            $result = $this->graphs->apply($actor, $source, $expectedVersion, $graph);
            $results[] = $result;
            $expectedVersion = $result->sourceVersion;
        }

        return new ImportDocumentResult($results, $expectedVersion, $batch->complete, $batch->continuation);
    }
}

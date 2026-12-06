<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportPlan;
use Calendify\Core\Api\Operations\Importing\InputsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\BoundedDocument;
use Calendify\Core\Extension\Contract\Import\SourceScope;
use Calendify\Core\Orchestration\ImportGraphWorkflow;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Doctrine\DBAL\Connection;

/** Current source authority before bounded parsing; no graph writes while preparing input.
 * @internal
 */
final readonly class ImportInputs implements InputsInterface
{
    public function __construct(
        private Connection $connection,
        private ImportPreparation $preparation,
        private ImportGraphWorkflow $graphs,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
    ) {
        if (!$graphs->usesConnection($connection)) {
            throw new InvalidInput('import.connection_mismatch');
        }
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    public function prepare(AuthenticatedAccount $actor, Identity $source, BoundedDocument $document): ImportPlan
    {
        $scope = $this->transactionManager->run(function () use ($actor, $source): SourceScope {
            $row = $this->importSourceWorkflow->lock($actor, $source);

            return new SourceScope(
                $source,
                Identity::fromBytes((string) $row['publisher_uuid']),
                (string) $row['source_key'],
                (string) $row['format_key'],
            );
        });

        return $this->preparation->prepare($document, $scope, $this->graphs->validatePayload(...));
    }
}

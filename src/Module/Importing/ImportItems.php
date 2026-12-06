<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportResult;
use Calendify\Core\Api\Operations\Importing\ItemsInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Extension\Contract\Import\ImportPublication;
use Calendify\Core\Module\Publishing\EventRelationWorkflow;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\OperationLog;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/** Apply definitions without completing a source or removing absent entities.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ImportItems implements ItemsInterface
{
    public function __construct(
        private ImportDefinitions $definitions,
        private Connection $connection,
        private ClockInterface $clock,
        private TypeRegistry $types,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
        private OperationLog $operationLog,
        private EventRelationWorkflow $eventRelationWorkflow,
        private Persistence\ImportPublicationQueries $importPublicationQueries,
        private Persistence\IdentityQueries $identityQueries,
        private int $maxCollectionsPerPublisher = 1000,
    ) {
        if ($maxCollectionsPerPublisher < 1) {
            throw new InvalidInput('limits.invalid');
        }
    }

    public function apply(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        ImportPublication $item,
    ): ImportResult {
        return $this->transactionManager->run(function () use ($actor, $source, $sourceVersion, $item): ImportResult {
            $sources = $this->importSourceWorkflow;
            $row = $sources->lock($actor, $source);
            if ((string) $row['version'] !== $sourceVersion) {
                throw new OperationFailed(
                    'write.precondition_failed',
                    failureKind: FailureKind::Precondition,
                    failureCode: 'write.precondition_failed',
                );
            }

            $result = (new ImportItemWorkflow(
                definitions: $this->definitions,
                connection: $this->connection,
                types: $this->types,
                maxCollections: $this->maxCollectionsPerPublisher,
                operationLog: $this->operationLog,
                importPublicationQueries: $this->importPublicationQueries,
                identityQueries: $this->identityQueries,
            ))->apply($actor, $source, $row, $item, $this->clock->now());
            $version = $result['changed'] ? $sources->advance($row, $this->clock->now()) : (string) $row['version'];

            $warnings = $result['warnings'];
            if ($result['timeChanged'] && EventType::KEY === $item->draft->type) {
                $warnings = [...$warnings, ...$this->eventRelationWorkflow->timeWarnings($result['internal'])];
            }

            return new ImportResult($result['id'], $result['version'], $version, $result['changed'], $warnings);
        });
    }
}

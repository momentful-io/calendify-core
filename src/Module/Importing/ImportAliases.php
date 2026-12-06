<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportResult;
use Calendify\Core\Api\Operations\Importing\AliasesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Import\ExternalKey;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Psr\Clock\ClockInterface;

/**
 * @internal
 */
final readonly class ImportAliases implements AliasesInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
        private ImportAliasWorkflow $importAliasWorkflow,
    ) {}

    public function bind(
        AuthenticatedAccount $actor,
        Identity $source,
        string $sourceVersion,
        Identity $target,
        string $targetVersion,
        ExternalKey $key,
    ): ImportResult {
        return $this->transactionManager->run(
            function () use ($actor, $source, $sourceVersion, $target, $targetVersion, $key): ImportResult {
                $sources = $this->importSourceWorkflow;
                $row = $sources->lock($actor, $source);
                if ((string) $row['version'] !== $sourceVersion) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $changed = $this->importAliasWorkflow->bind(
                    $row,
                    $source,
                    $target,
                    $targetVersion,
                    $key,
                    $this->clock->now(),
                );
                $version = $changed ? $sources->advance($row, $this->clock->now()) : (string) $row['version'];

                return new ImportResult($target, $targetVersion, $version, $changed);
            },
        );
    }
}

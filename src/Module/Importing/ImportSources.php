<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\Operations\Importing\SourcesInterface;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Psr\Clock\ClockInterface;

/**
 * @internal
 */
final readonly class ImportSources implements SourcesInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private ImportSourceWorkflow $importSourceWorkflow,
    ) {}

    public function register(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $key,
        string $format,
    ): ImportSourceRevision {
        foreach ([$key, $format] as $value) {
            if (!preg_match('/\A[a-z][a-z0-9_.:-]{0,95}\z/', $value)) {
                throw new InvalidInput('import.invalid_source');
            }
        }

        return $this->transactionManager->run(
            fn(): ImportSourceRevision => $this->importSourceWorkflow->register(
                $actor,
                $publisher,
                $key,
                $format,
                $this->clock->now(),
            ),
        );
    }

    public function current(AuthenticatedAccount $actor, Identity $source): ImportSourceRevision
    {
        return $this->transactionManager->read(function () use ($actor, $source): ImportSourceRevision {
            $row = $this->importSourceWorkflow->read($actor, $source);

            return new ImportSourceRevision($source, (string) $row['version']);
        });
    }
}

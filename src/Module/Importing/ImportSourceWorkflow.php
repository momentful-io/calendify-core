<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Importing;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\Dto\ImportSourceRevision;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Module\Publishing\PublicationAccess;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;

/** Ordered active-account -> publisher -> source guard. Ownership/format are immutable.
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One of the dependencies is the CoreAction enum.
 */
final readonly class ImportSourceWorkflow
{
    public function __construct(
        private OperationLog $operationLog,
        private PublicationAccess $publicationAccess,
        private PublisherQueries $publisherQueries,
        private ActionAccess $actionAccess,
        private Persistence\SourceQueries $sourceQueries,
    ) {}

    public function register(
        AuthenticatedAccount $actor,
        Identity $publisher,
        string $key,
        string $format,
        DateTimeImmutable $now,
    ): ImportSourceRevision {
        $account = $this->publicationAccess->actor($actor, true);
        $owner = $this->publisherQueries->key($publisher, true);
        if (null === $owner) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $actions = $this->actionAccess;
        $actions->require($account, CoreAction::PublisherManage->value, (string) $owner);
        $actions->require($account, CoreAction::ContentImportFile->value, (string) $owner);
        $row = $this->sourceQueries->registeredSource($owner, $key);
        if (false !== $row) {
            if ($row['format_key'] !== $format) {
                throw new OperationFailed('import.source_conflict', failureCode: 'import.source_conflict');
            }

            return new ImportSourceRevision(
                Identity::fromBytes((string) $row['public_uuid']), (string) $row['version'],
            );
        }
        $id = Identity::create();
        $timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->sourceQueries->insertSource($id, $owner, $key, $format, $timestamp);
        $this->operationLog->record('import.source_create', 'success', $now, $account, $id, resourceVersion: '1');

        return new ImportSourceRevision($id, '1');
    }

    /** Current nonlocking status admission; writes must continue to use lock().
     * @return array<string, mixed>
     */
    public function read(AuthenticatedAccount $actor, Identity $source): array
    {
        $account = $this->publicationAccess->actor($actor, false);
        $row = $this->sourceQueries->currentSource($source);
        if (false === $row) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $this->actionAccess->require($account, CoreAction::ContentImportFile->value, (string) $row['publisher_id']);

        return $row + ['actor_id' => $account->id, 'authority' => $account];
    }

    /** @return array<string, mixed> */
    public function lock(AuthenticatedAccount $actor, Identity $source): array
    {
        $account = $this->publicationAccess->actor($actor, true);
        $publisher = $this->sourceQueries->sourcePublisher($source);
        if (false === $publisher) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        if (false === $this->sourceQueries->lockSourcePublisher($publisher)) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }
        $this->actionAccess->require($account, CoreAction::ContentImportFile->value, (string) $publisher);
        $row = $this->sourceQueries->lockSource($source);
        if (false === $row || (string) $row['publisher_id'] !== (string) $publisher) {
            throw new OperationFailed('import.source_conflict', failureCode: 'import.source_conflict');
        }

        return $row + ['actor_id' => $account->id, 'authority' => $account];
    }

    /** @param array<string, mixed> $source */
    public function advance(array $source, DateTimeImmutable $now): string
    {
        $this->sourceQueries->advanceSource($now, $source);

        return (string) $this->sourceQueries->sourceVersion($source);
    }
}

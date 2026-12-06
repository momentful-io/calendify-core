<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use DateTimeImmutable;

/** Managed non-login identity creation after the application has established current authority.
 * @internal
 */
final readonly class ManagedAccounts
{
    public function __construct(
        private OperationLog $operationLog,
        private PublisherQueries $publisherQueries,
        private StorageKeys $storageKeys,
        private OwnershipQueries $ownershipQueries,
    ) {}

    public function create(
        AccountAuthority $account,
        string $name,
        string $visibility,
        string $ownerRole,
        DateTimeImmutable $now,
    ): Identity {
        $role = $this->publisherQueries->ownerRole($ownerRole);
        if (false === $role) {
            throw new OperationFailed(
                'installation.publisher_role_missing',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $id = Identity::create();
        $this->publisherQueries->insertManagedAccount($id, $name, $visibility, $account->id, $now);
        $internal = $this->storageKeys->inserted();
        $grant = $this->publisherQueries->insertPublisherOwner($account->id, $role, $internal);
        $owners = $this->ownershipQueries;
        $scope = $owners->createScope(new OwnershipTarget('publisher', $id), $internal, true);
        $owners->addOwner($scope, $account->id, $grant);
        $this->operationLog->record('publisher.create', 'success', $now, $account, $id);

        return $id;
    }
}

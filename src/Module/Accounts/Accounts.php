<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\IdentityAccess\Dto\Account as AccountIdentity;
use Calendify\Core\Api\IdentityAccess\Dto\AccountContext;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\AccountProfile;
use Calendify\Core\Api\IdentityAccess\Dto\AccountRevision;
use Calendify\Core\Api\IdentityAccess\Dto\AccountSettings;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Api\Value\Visibility;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/** Account identity, session revocation and owner settings within the common account resource.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class Accounts implements AccountApiInterface
{
    public function __construct(
        private ClockInterface $clock,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private AccountStore $accountStore,
        private ActionAccess $actionAccess,
        private Profile\AccountDisplays $accountDisplays,
        private Profile\AccountProfiles $accountProfiles,
        private Profile\AccountSettingsWorkflow $accountSettingsWorkflow,
        private Profile\AccountUpdates $accountUpdates,
        private Profile\ManagedAccounts $managedAccounts,
        private OperationLog $operationLog,
    ) {}

    public function current(AuthenticatedAccount $actor): AccountIdentity
    {
        return $this->transactionManager->read(function () use ($actor): AccountIdentity {
            $this->installationGuard->check();
            $row = $this->currentAccount->read($actor);
            if ('user' !== $row['kind']) {
                throw new AuthenticationDenied();
            }
            $username = $this->accountStore->username((string) $row['id']);

            return new AccountIdentity(
                $actor->id, $username, (string) $row['security_version'],
                $this->actionAccess->allows($row['authority'], CoreAction::PublisherCreate->value),
            );
        });
    }

    public function context(AuthenticatedAccount $actor): AccountContext
    {
        return $this->transactionManager->read(function () use ($actor): AccountContext {
            $this->installationGuard->check();
            $row = $this->currentAccount->read($actor);
            $display = $this->accountDisplays->read($actor, $row);
            $identity = new AccountIdentity(
                $actor->id, $display->username, (string) $row['security_version'],
                $this->actionAccess->allows($row['authority'], CoreAction::PublisherCreate->value),
            );

            return new AccountContext($identity, $display);
        });
    }

    public function profile(?AuthenticatedAccount $actor, Identity $id): ?AccountProfile
    {
        return $this->transactionManager->read(function () use ($actor, $id): ?AccountProfile {
            $this->installationGuard->check();

            return $this->accountProfiles->read($actor, $id);
        });
    }

    public function logoutEverywhere(AuthenticatedAccount $actor): void
    {
        $this->transactionManager->run(function () use ($actor): void {
            $this->installationGuard->check();
            $row = $this->currentAccount->lock($actor);
            if ('user' !== $row['kind']) {
                throw new AuthenticationDenied();
            }
            $this->accountStore->advanceSecurityVersion((string) $row['id']);
            $now = $this->clock->now();
            $this->accountStore->revokeRefreshTokens((string) $row['id'], $now);
            $this->operationLog->record(
                'authentication.logout_all',
                'success',
                $now,
                Identity::fromBytes((string) $row['public_uuid']),
                $actor->id,
            );
        });
    }

    public function settings(AuthenticatedAccount $actor): AccountSettings
    {
        return $this->transactionManager->read(function () use ($actor): AccountSettings {
            $this->installationGuard->check();
            $account = $this->currentAccount->read($actor);

            return $this->accountSettingsWorkflow->read($actor, $account);
        });
    }

    public function createManaged(
        AuthenticatedAccount $actor,
        string $name,
        Visibility|string $visibility = Visibility::Private,
    ): AccountRevision {
        $visibility = $visibility instanceof Visibility ? $visibility->value : $visibility;
        $this->accountUpdates->validate(
            ['displayName' => $name, 'profileVisibility' => $visibility, 'biography' => '', 'website' => null],
            true,
        );

        return $this->transactionManager->run(function () use ($actor, $name, $visibility): AccountRevision {
            $this->installationGuard->check();
            $account = $this->currentAccount->lock($actor);
            if ('user' !== $account['kind']) {
                throw new AuthorizationDenied($account['authority'], CoreAction::PublisherCreate->value);
            }
            $this->actionAccess->require($account['authority'], CoreAction::PublisherCreate->value);
            $id = $this->managedAccounts->create(
                $account['authority'],
                $name,
                $visibility,
                'calendify.publisher_owner',
                $this->clock->now(),
            );

            return new AccountRevision($id, '1');
        });
    }

    public function currentVersion(AuthenticatedAccount $actor, Identity $id): AccountRevision
    {
        return $this->transactionManager->read(function () use ($actor, $id): AccountRevision {
            $this->installationGuard->check();
            $account = $this->currentAccount->read($actor);
            $row = ($this->accountStore)->profileMetadata($id)
                ?: throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            try {
                $this->accountUpdates->requireWrite($account['authority'], $id, $row);
            } catch (AuthorizationDenied $failure) {
                throw new AuthorizationDenied(
                    $failure->actor,
                    $failure->action,
                    $id,
                    $this->accountProfiles->visible($row, $account, $actor) ? 'access.denied' : 'resource.not_found',
                );
            }

            return new AccountRevision($id, (string) $row['version']);
        });
    }

    public function update(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        AccountPatch $patch,
    ): AccountRevision {
        try {
            return $this->transactionManager->run(
                function () use ($actor, $id, $expectedVersion, $patch): AccountRevision {
                    $this->installationGuard->check();
                    $account = $this->currentAccount->lock($actor);
                    $result = $this->accountUpdates->patch($account['authority'], $id, $expectedVersion, $patch);
                    if ($result->version !== $expectedVersion) {
                        $this->operationLog->record(
                            'account.update',
                            'success',
                            $this->clock->now(),
                            $account['authority'],
                            $id,
                            resourceVersion: $result->version,
                        );
                    }

                    return $result;
                },
            );
        } catch (UniqueConstraintViolationException) {
            throw new OperationFailed('profile.address_unavailable', failureCode: 'profile.address_unavailable');
        }
    }
}

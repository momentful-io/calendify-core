<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Independent original custody and contextual publication/profile admission.
 * @internal
 */
final readonly class MediaAccess
{
    public function __construct(
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private PublisherQueries $publisherQueries,
        private ActionAccess $actionAccess,
        private OwnershipQueries $ownershipQueries,
    ) {}

    /** @return array<string,mixed> */
    public function account(AuthenticatedAccount $actor, bool $write = false): array
    {
        $this->installationGuard->check();

        return $write ? ($this->currentAccount)->lock($actor) : ($this->currentAccount)->read($actor);
    }

    /** @param array<string,mixed> $account */
    public function publisher(
        AuthenticatedAccount $actor,
        array $account,
        ?Identity $publisher,
        string $action,
    ): ?string {
        if (null === $publisher) {
            $this->personal($actor, $account);

            return null;
        }
        $internal = $this->publisherQueries->key($publisher) ?? throw new OperationFailed(
            'resource.not_found',
            failureKind: FailureKind::NotFound,
            failureCode: 'resource.not_found',
        );
        $this->actionAccess->require($account['authority'], $action, $internal);

        return $internal;
    }

    /** @param array<string,mixed> $account */
    public function personal(AuthenticatedAccount $actor, array $account): void
    {
        if ('user' !== $account['kind'] || null !== $actor->clientCredential) {
            throw new AuthorizationDenied($account['authority'], 'media.personal');
        }
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $asset
     */
    public function require(
        AuthenticatedAccount $actor,
        array $account,
        array $asset,
        string $action = CoreAction::MediaManage->value,
    ): void {
        try {
            $owners = $this->ownershipQueries;
            $scope = $owners->scope(
                new OwnershipTarget('media', Identity::fromBytes((string) $asset['public_uuid'])),
                (string) $asset['id'],
                false,
            );
            if ($this->directOwner($actor, $account, $scope)) {
                return;
            }
            if (null !== $asset['publisher_id']) {
                $this->actionAccess->require($account['authority'], $action, (string) $asset['publisher_id']);

                return;
            }
            $this->personal($actor, $account);
            if ((false !== $scope && '1' === (string) $scope['resolved'])
                || (string) $account['id'] !== (string) $asset['uploaded_by']) {
                throw new AuthorizationDenied($account['authority'], $action);
            }
        } catch (AuthorizationDenied) {
            throw new AuthorizationDenied(
                $account['authority'],
                $action,
                Identity::fromBytes((string) $asset['public_uuid']),
                'resource.not_found',
            );
        }
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed>|false $scope
     */
    private function directOwner(AuthenticatedAccount $actor, array $account, array|false $scope): bool
    {
        return false !== $scope && '1' === (string) $scope['resolved'] && 'user' === $account['kind']
            && null === $actor->clientCredential
            && $this->ownershipQueries->member((string) $scope['id'], (string) $account['id']);
    }

    /** @param array<string,mixed> $asset */
    public function version(array $asset, string $expected): void
    {
        if ((string) $asset['version'] !== $expected) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
    }

    /** @param array<string,mixed> $asset */
    public function ready(array $asset): void
    {
        if ('ready' !== $asset['state']) {
            throw new OperationFailed('media.original_not_ready');
        }
    }
}

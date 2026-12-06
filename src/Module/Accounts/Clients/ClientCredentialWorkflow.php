<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\IssuedClientCredential;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Accounts\Persistence\PublisherQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/** Account guards precede credential and resource locks. Issuance effects commit atomically.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ClientCredentialWorkflow
{
    public function __construct(
        private OperationLog $operationLog,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private RoleGrants $roleGrants,
        private SecurityQueries $securityQueries,
        private PublisherQueries $publisherQueries,
    ) {}

    /** @param list<string> $actions */
    public function issue(
        AuthenticatedAccount $operator,
        Identity $account,
        RoleScope $scope,
        array $actions,
        DateTimeImmutable $expiresAt,
        DateInterval $maximumLifetime,
    ): IssuedClientCredential {
        $this->installationGuard->check();
        $accounts = $this->currentAccount->lockPair($operator, $account);
        $this->actionAccess->require($accounts['actor']['authority'], CoreAction::RolesManage->value);
        if ('integration' !== $accounts['target']['kind']) {
            throw new OperationFailed('credential.integration_account_required');
        }
        $resolved = $this->scope($scope);
        $grants = $this->roleGrants;
        foreach ($actions as $action) {
            if (!\in_array($action, ['publication.read', 'publisher.read'], true)
                && !$grants->allows(
                    (string) $accounts['target']['id'],
                    $action,
                    $resolved['publisher'],
                    $resolved['publication_id'],
                )) {
                throw new AuthorizationDenied(
                    $accounts['actor']['authority'],
                    'credential.delegate',
                    $account,
                    'credential.action_not_granted',
                );
            }
        }
        $now = $this->now();
        $expiresAt = $expiresAt->setTimezone(new DateTimeZone('UTC'));
        if ($expiresAt <= $now || $expiresAt > $now->add($maximumLifetime)) {
            throw new OperationFailed('credential.expiry_outside_policy');
        }
        $secret = ClientSecret::issue();
        $this->securityQueries->insertCredential($secret, $accounts, $resolved, $now, $expiresAt);
        $internal = $this->securityQueries->insertedCredential();
        foreach ($actions as $action) {
            $this->securityQueries->insertClientAction($internal, $action);
        }
        $this->operationLog->record(
            'credential.issue',
            'success',
            $now,
            $accounts['actor']['authority'],
            $secret->selector,
        );

        return new IssuedClientCredential($secret, $expiresAt);
    }

    /** @return array{publisher: string, publisher_id: ?string, publication_id: ?string} */
    private function scope(RoleScope $scope): array
    {
        if (null === $scope->id || 'global' === $scope->kind) {
            throw new InvalidInput('credential.invalid_scope');
        }
        if ('publisher' === $scope->kind) {
            $id = $this->publisherQueries->key($scope->id, true);
            if (null === $id) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }

            return ['publisher' => (string) $id, 'publisher_id' => (string) $id, 'publication_id' => null];
        }
        $row = $this->securityQueries->credentialPublication($scope->id);
        if (false === $row) {
            throw new OperationFailed(
                'resource.not_found',
                failureKind: FailureKind::NotFound,
                failureCode: 'resource.not_found',
            );
        }

        return [
            'publisher' => (string) $row['publisher_id'],
            'publisher_id' => null,
            'publication_id' => (string) $row['id'],
        ];
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable((string) $this->securityQueries->credentialClock(), new DateTimeZone('UTC'));
    }

    public function revoke(AuthenticatedAccount $operator, Identity $credential): void
    {
        $this->installationGuard->check();
        $target = $this->securityQueries->credentialAccount($credential);
        $accounts = $this->currentAccount->lockMany(
            $operator,
            false === $target ? [] : [Identity::fromBytes((string) $target)],
        );
        $actor = $accounts[(string) $operator->id]['authority'];
        $this->actionAccess->require($actor, CoreAction::RolesManage->value);
        if (false === $target || !isset($accounts[(string) Identity::fromBytes((string) $target)])) {
            return;
        }
        $row = $this->securityQueries->lockCredential($credential, $accounts, $target);
        if (false === $row || null !== $row['revoked_at']) {
            return;
        }
        $now = $this->now();
        $this->securityQueries->revokeCredential($now, $row);
        $this->operationLog->record('credential.revoke', 'success', $now, $actor, $credential);
    }
}

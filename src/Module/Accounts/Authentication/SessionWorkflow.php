<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\SessionAuthentication;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\RefreshToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SessionRows;
use Calendify\Core\Module\Access\SessionAuthorities;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** Account-serialized session-family lifecycle. Replay revocation commits before a denial is raised.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class SessionWorkflow
{
    private SessionRows $rows;

    public function __construct(
        Connection $connection,
        private Transactions $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private SessionAuthorities $sessionAuthorities,
        private AccountQueries $accountQueries,
        private OperationLog $operationLog,
        private int $lifetimeSeconds = 43200,
        string $purpose = 'native',
    ) {
        if ($lifetimeSeconds < 60 || $lifetimeSeconds > 2592000 || !\in_array($purpose, ['native', 'api'], true)) {
            throw new InvalidInput('session.invalid_lifetime');
        }
        $this->rows = new SessionRows($connection, $purpose);
    }

    public function begin(AuthenticatedAccount $actor): SessionAuthentication
    {
        if (null !== $actor->clientCredential || null !== $actor->sessionFamily) {
            throw new OperationFailed(
                'authentication.password_required',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $this->transactionManager->run(function () use ($actor): SessionAuthentication {
            $this->installationGuard->check();
            $account = $this->currentAccount->lock($actor);
            $now = $this->rows->now();
            $family = Identity::create();
            $result = $this->rows->insert(
                (string) $account['id'],
                $actor,
                $family,
                $now->modify('+' . $this->lifetimeSeconds . ' seconds'),
            );
            $this->operationLog->record(
                'authentication.session_issue',
                'success',
                $now,
                Identity::fromBytes((string) $account['public_uuid']),
                $family,
            );

            return $result;
        });
    }

    public function assertReady(): void
    {
        $this->installationGuard->check();
    }

    public function rotate(RefreshToken $token): SessionAuthentication
    {
        $result = $this->transactionManager->run(function () use ($token): ?SessionAuthentication {
            $this->installationGuard->check();
            $current = $this->rows->lock($token);
            if (null === $current) {
                return null;
            }

            return $this->rotateCurrent($current['account'], $current['action']);
        });
        if (null === $result) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $action
     */
    private function rotateCurrent(array $account, array $action): ?SessionAuthentication
    {
        $now = $this->rows->now();
        $family = Identity::fromBytes((string) $action['family_id']);
        if (null !== $action['consumed_at']) {
            $this->rows->revoke((string) $account['id'], $family, $now);
            $this->operationLog->record(
                'authentication.refresh',
                'replay',
                $now,
                Identity::fromBytes((string) $account['public_uuid']),
                $family,
            );

            return null;
        }
        if (!$this->usable($account, $action, $now)) {
            return null;
        }
        $actor = new AuthenticatedAccount(
            Identity::fromBytes((string) $account['public_uuid']),
            (string) $account['security_version'],
            sessionFamily: $family,
        );
        $this->sessionAuthorities->requireLive((string) $account['id'], $actor);
        $this->accountQueries->consumeRefreshAction($now, $action);
        $result = $this->rows->insert(
            (string) $account['id'],
            $actor,
            $family,
            new DateTimeImmutable((string) $action['expires_at'], new DateTimeZone('UTC')),
        );
        $this->operationLog->record(
            'authentication.refresh',
            'success',
            $now,
            Identity::fromBytes((string) $account['public_uuid']),
            $family,
        );

        return $result;
    }

    /** @param array<string, mixed> $account
     * @param array<string, mixed> $action
     */
    private function usable(array $account, array $action, DateTimeImmutable $now): bool
    {
        return 'user' === $account['kind'] && 'active' === $account['state'] && null !== $account['activated_at']
            && (string) $account['security_version'] === (string) $action['security_version']
            && null === $action['revoked_at']
            && $action['expires_at'] > $now->format('Y-m-d H:i:s.u');
    }

    public function logout(AuthenticatedAccount $actor): void
    {
        if (null === $actor->sessionFamily || null !== $actor->clientCredential) {
            throw new OperationFailed(
                'authentication.session_required',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $this->transactionManager->run(function () use ($actor): void {
            $this->installationGuard->check();
            $account = $this->currentAccount->lock(new AuthenticatedAccount($actor->id, $actor->securityVersion));
            $now = $this->rows->now();
            if ($this->rows->revoke((string) $account['id'], $actor->sessionFamily, $now) > 0) {
                $this->operationLog->record(
                    'authentication.logout',
                    'success',
                    $now,
                    Identity::fromBytes((string) $account['public_uuid']),
                    $actor->sessionFamily,
                );
            }
        });
    }

    public function failed(string $code): void
    {
        $this->installationGuard->check();
        $this->operationLog->record('authentication.refresh', $code, $this->rows->now());
    }
}

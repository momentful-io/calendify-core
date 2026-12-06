<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Clients;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ClientAuthentication;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use SensitiveParameter;

/** Secret verification and authentication audit share the current account and credential transaction.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ClientLoginWorkflow
{
    public function __construct(
        private InstallationGuard $installationGuard,
        private Transactions $transactionManager,
        private SecurityQueries $securityQueries,
        private CurrentAccount $currentAccount,
        private OperationLog $operationLog,
    ) {}

    public function authenticate(#[SensitiveParameter] ClientSecret $secret): ClientAuthentication
    {
        return $this->transactionManager->run(function () use ($secret): ClientAuthentication {
            $this->installationGuard->check();
            $candidate = $this->securityQueries->clientLoginCandidate($secret);
            if (false === $candidate) {
                hash_equals(str_repeat("\0", 32), $secret->digest());
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $actor = new AuthenticatedAccount(
                Identity::fromBytes((string) $candidate['account_uuid']),
                (string) $candidate['security_version'],
                $secret->selector,
            );
            try {
                $account = $this->currentAccount->lock($actor);
            } catch (DomainException) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $current = $this->securityQueries->lockClientLogin($secret, $account);
            if (false === $current || !hash_equals((string) $current['token_hash'], $secret->digest())) {
                throw new OperationFailed(
                    'authentication.invalid',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $now = $this->now();
            $this->operationLog->record(
                'authentication.client',
                'success',
                $now,
                $account['authority'],
                $secret->selector,
            );

            return new ClientAuthentication(
                $actor,
                new DateTimeImmutable((string) $current['expires_at'], new DateTimeZone('UTC')),
            );
        });
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable((string) $this->securityQueries->clientLoginClock(), new DateTimeZone('UTC'));
    }

    public function failed(string $code): void
    {
        $this->assertReady();
        $this->operationLog->record('authentication.client', $code, $this->now());
    }

    public function assertReady(): void
    {
        $this->installationGuard->check();
    }
}

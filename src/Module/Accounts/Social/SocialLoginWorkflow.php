<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Social\SocialFlow;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Access\Persistence\CurrentAccountQueries;
use Calendify\Core\Module\Accounts\Authentication\InteractiveAccount;
use Calendify\Core\Module\Accounts\Persistence\SocialIdentityQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;
use SensitiveParameter;

/** Current account-first lock/link recheck, with the same human policy and audit as password login.
 * The shared transaction entry also enforces the caller-owned transaction guard.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SocialLoginWorkflow
{
    public function __construct(
        private CurrentAccountQueries $currentAccounts,
        private Connection $connection,
        private OperationLog $operationLog,
        private OperationAvailability $operationAvailability,
        private InstallationGuard $installationGuard,
        private ProviderAccountIntents $providerAccountIntents,
        private SocialIdentityQueries $socialIdentityQueries,
        private Transactions $transactionManager,
    ) {}

    public function loginAvailable(): bool
    {
        return $this->operationAvailability->allows('social.login');
    }

    public function assertLoginAvailable(): void
    {
        $this->operationAvailability->require('social.login');
        $this->assertReady();
    }

    public function assertReady(): void
    {
        $this->installationGuard->check();
    }

    public function accountFlow(#[SensitiveParameter] string $intent): SocialFlow
    {
        $this->assertReady();

        return $this->providerAccountIntents->flow($intent);
    }

    /** @return array<string, mixed>|null */
    public function candidate(ProviderIdentity $identity): ?array
    {
        $row = $this->socialIdentityQueries->candidate($identity);

        return false === $row ? null : $row;
    }

    /** @param array<string, mixed> $candidate */
    public function complete(ProviderIdentity $identity, array $candidate, DateTimeImmutable $now): AuthenticatedAccount
    {
        return $this->transactionManager->run(
            fn(): AuthenticatedAccount => $this->completeLocked($identity, $candidate, $now),
        );
    }

    /** Shared current-link policy inside a caller-owned outer transaction, including a concurrent signup winner.
     * @param array<string, mixed> $candidate
     */
    public function completeLocked(
        ProviderIdentity $identity,
        array $candidate,
        DateTimeImmutable $now,
    ): AuthenticatedAccount {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('transaction.outer_required');
        }
        $this->assertReady();
        $row = $this->currentAccounts->currentByUuid(Identity::fromBytes((string) $candidate['public_uuid']));
        $link = false === $row ? false : ($this->socialIdentityQueries)->currentLink($identity, (string) $row['id']);
        if (false === $row || false === $link || $link !== $candidate['social_uuid']
            || (string) $row['id'] !== (string) $candidate['id']
            || (string) $row['security_version'] !== (string) $candidate['security_version']) {
            throw new OperationFailed(
                'authentication.invalid',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        InteractiveAccount::require((string) $row['kind'], (string) $row['state'], null !== $row['activated_at']);
        $account = Identity::fromBytes((string) $row['public_uuid']);
        $this->operationLog->record(
            'authentication.login',
            'success',
            $now,
            Identity::fromBytes((string) $row['public_uuid']),
            $account,
        );

        return new AuthenticatedAccount($account, (string) $row['security_version']);
    }

    public function failed(string $code, DateTimeImmutable $now): void
    {
        $this->operationLog->record('authentication.login', $code, $now);
    }
}

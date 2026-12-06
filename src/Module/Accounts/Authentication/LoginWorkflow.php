<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * @internal
 */
final readonly class LoginWorkflow
{
    public function __construct(
        private InstallationGuard $installationGuard,
        private AccountQueries $accountQueries,
        private Transactions $transactionManager,
        private OperationLog $operationLog,
    ) {}

    /** @return array<string, mixed>|null */
    public function candidate(#[SensitiveParameter] string $identifier): ?array
    {
        $this->installationGuard->check();
        if (\strlen($identifier) > 1024) {
            return null;
        }
        try {
            $username = (new AccountKeys())->username($identifier);
        } catch (InvalidArgumentException) {
            return null;
        }
        try {
            $email = (new AccountKeys())->email($identifier);
        } catch (InvalidArgumentException) {
            $email = null;
        }
        $rows = $this->accountQueries->loginCandidates($username, $email);

        // Imported cross-namespace ambiguity is never resolved by guessing an account.
        return 1 === \count($rows) ? $rows[0] : null;
    }

    /** @param array<string, mixed> $candidate */
    public function complete(array $candidate, ?string $replacementHash, DateTimeImmutable $now): AuthenticatedAccount
    {
        return $this->transactionManager->run(
            function () use ($candidate, $replacementHash, $now): AuthenticatedAccount {
                $this->installationGuard->check();
                $row = $this->accountQueries->lockLoginAccount($candidate);
                if (false === $row || $row['password_hash'] !== $candidate['password_hash']
                    || (string) $row['security_version'] !== (string) $candidate['security_version']) {
                    throw new OperationFailed(
                        'authentication.invalid',
                        failureKind: FailureKind::Authentication,
                        failureCode: 'authentication.invalid',
                    );
                }
                InteractiveAccount::require(
                    (string) $row['kind'],
                    (string) $row['state'],
                    null !== $row['activated_at'],
                );
                if (null !== $replacementHash) {
                    $this->accountQueries->replacePasswordHash($replacementHash, $row);
                }
                $identity = Identity::fromBytes((string) $row['public_uuid']);
                $this->operationLog->record(
                    'authentication.login',
                    'success',
                    $now,
                    Identity::fromBytes((string) $row['public_uuid']),
                    $identity,
                );

                return new AuthenticatedAccount($identity, (string) $row['security_version']);
            },
        );
    }

    public function failed(string $code, DateTimeImmutable $now): void
    {
        $this->operationLog->record('authentication.login', $code, $now);
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Identity\AccountReservations;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;

/**
 * @internal
 */
final readonly class RegistrationConfirmation
{
    public function __construct(
        private Transactions $transactionManager,
        private AccountReservations $accountReservations,
        private AccountQueries $accountQueries,
        private RegistrationDefaultRoles $registrationDefaultRoles,
        private OperationLog $operationLog,
    ) {}

    public function consume(#[SensitiveParameter] ConfirmationToken $token, DateTimeImmutable $now): Identity
    {
        $instant = $now;
        $now = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');

        return $this->transactionManager->run(function () use ($token, $now, $instant): Identity {
            $this->accountReservations->guardPolicy();
            $accountId = $this->accountQueries->confirmationAccountId($token);
            if (false === $accountId) {
                throw new OperationFailed('confirmation.invalid_or_expired');
            }
            // Every action transition locks its account first, then the particular action.
            $account = $this->accountQueries->lockConfirmationAccount($accountId);
            $action = $this->accountQueries->lockConfirmationAction($token, $accountId);
            if (!$this->valid($account, $action, $token, $now)) {
                throw new OperationFailed('confirmation.invalid_or_expired');
            }
            $this->registrationDefaultRoles->assign(
                (string) $accountId,
                $instant,
                Identity::fromBytes((string) $account['public_uuid']),
            );
            $this->accountQueries->activateConfirmedAccount($now, $accountId);
            $this->accountQueries->consumeConfirmationAction($now, $action);
            $this->accountQueries->revokeOtherConfirmations($now, $accountId);
            $version = (string) $this->accountQueries->confirmedAccountVersion($accountId);
            $this->operationLog->record(
                'registration.confirm',
                'success',
                $instant,
                Identity::fromBytes((string) $account['public_uuid']),
                Identity::fromBytes((string) $account['public_uuid']),
                resourceVersion: $version,
            );

            return Identity::fromBytes((string) $account['public_uuid']);
        });
    }

    /**
     * @param array<string, mixed>|false $account
     * @param array<string, mixed>|false $action
     *
     * @phpstan-assert-if-true array<string, mixed> $account
     * @phpstan-assert-if-true array<string, mixed> $action
     */
    private function valid(
        array|false $account,
        array|false $action,
        #[SensitiveParameter] ConfirmationToken $token,
        string $now,
    ): bool {
        if (false === $account || false === $action) {
            return false;
        }

        return $this->pendingAccount($account, $now) && $this->liveAction($action, $now)
            && (string) $action['security_version'] === (string) $account['security_version']
            && hash_equals((string) $action['token_hash'], $token->digest());
    }

    /** @param array<string, mixed> $account */
    private function pendingAccount(array $account, string $now): bool
    {
        return 'user' === $account['kind'] && 'pending' === $account['state'] && null === $account['activated_at']
            && null !== $account['pending_until']
            && $account['pending_until'] > $now;
    }

    /** @param array<string, mixed> $action */
    private function liveAction(array $action, string $now): bool
    {
        return 'confirm' === $action['kind'] && null === $action['consumed_at']
            && null === $action['revoked_at']
            && $action['expires_at'] > $now;
    }
}

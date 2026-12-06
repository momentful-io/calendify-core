<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Identity;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\AccountIdentityInterface;
use Calendify\Core\Api\IdentityAccess\Dto\ConfirmationMessage;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery as ConfirmationDeliveryInterface;
use Calendify\Core\Module\Accounts\Authentication\AccountReauthentication;
use Calendify\Core\Module\Accounts\Payload\EmailChangePayload;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Persistence\IdentityChangeQueries;
use Calendify\Core\Module\Accounts\Registration\RegistrationPolicy;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\SecurityLimits;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Reauthenticated identity transitions hold current account, uniqueness and action locks in one transaction. Mail follows commit.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class IdentityChanges implements AccountIdentityInterface
{
    public function __construct(
        private ClockInterface $clock,
        private RegistrationPolicy $policy,
        private SecurityLimits $limits,
        private ConfirmationDeliveryInterface $delivery,
        private TransactionManager $transactionManager,
        private IdentityChangeQueries $identityChangeQueries,
        private InstallationGuard $installationGuard,
        private AccountQueries $accountQueries,
        private OperationLog $operationLog,
        private AccountReauthentication $accountReauthentication,
    ) {}

    public function username(
        AuthenticatedAccount $actor,
        string $expectedVersion,
        string $username,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): void {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $key = $this->policy->usernameKey($username);
        $this->transactionManager->run(
            function () use ($actor, $expectedVersion, $username, $key, $password, $providerProof): void {
                $account = $this->context(
                    $actor,
                    $expectedVersion,
                    $password,
                    SensitiveAccountAction::Username,
                    $providerProof,
                );
                if ($account['username'] === $username) {
                    return;
                }
                $queries = $this->identityChangeQueries;
                $owner = (string) $account['id'];
                if ($queries->usernameTaken($key, $owner)) {
                    throw new OperationFailed('account.username_unavailable');
                }
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $queries->rename($owner, $username, $key);
                $queries->revoke($owner, $now->format('Y-m-d H:i:s.u'));
                $this->operationLog->record('account.username_change', 'success', $now, $actor->id, $actor->id);
            },
        );
    }

    /** @return array<string, mixed> */
    private function context(
        AuthenticatedAccount $actor,
        string $version,
        #[SensitiveParameter] string $password,
        SensitiveAccountAction $purpose,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): array {
        $this->installationGuard->check();
        $account = $this->accountReauthentication->lock($actor, $password, $purpose, $providerProof);
        if ((string) $account['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }

        return $account;
    }

    public function requestEmail(
        AuthenticatedAccount $actor,
        string $expectedVersion,
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): void {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $key = $this->policy->emailKey($email);
        $message = $this->transactionManager->run(
            function () use ($actor, $expectedVersion, $email, $key, $password, $providerProof): ?ConfirmationMessage {
                $account = $this->context(
                    $actor,
                    $expectedVersion,
                    $password,
                    SensitiveAccountAction::Email,
                    $providerProof,
                );
                $owner = (string) $account['id'];
                $queries = $this->identityChangeQueries;
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $this->operationLog->record('account.email_change_request', 'accepted', $now, $actor->id, $actor->id);
                if ($queries->emailTaken($key, $owner)) {
                    return null;
                }
                $queries->revoke($owner, $now->format('Y-m-d H:i:s.u'), 'email-change');
                $token = ConfirmationToken::issue();
                $expires = $now->modify('+24 hours');
                $queries->emailProof(
                    $owner,
                    (string) $account['security_version'],
                    $token,
                    $expires->format('Y-m-d H:i:s.u'),
                    $email,
                );

                return new ConfirmationMessage($email, $token, $expires, 'email-change');
            },
        );
        if (null !== $message) {
            $this->delivery->send($message);
        }
    }

    public function confirmEmail(#[SensitiveParameter] string $token, ClientAddress $address): void
    {
        $this->limits->confirmation($address);
        $proof = ConfirmationToken::parse($token);
        $this->transactionManager->run(function () use ($proof): void {
            $this->installationGuard->check();
            $accounts = $this->accountQueries;
            $owner = $accounts->confirmationAccountId($proof);
            if (false === $owner) {
                throw new OperationFailed('email_change.invalid_or_expired');
            }
            $account = $accounts->lockConfirmationAccount($owner);
            $action = $accounts->lockConfirmationAction($proof, $owner);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            if (!$this->active($account)
                || !$this->liveAction(
                    $action,
                    $proof,
                    (string) $account['security_version'],
                    $now,
                )) {
                throw new OperationFailed('email_change.invalid_or_expired');
            }
            $email = (new EmailChangePayload())->email((string) $action['payload']);
            $key = $this->policy->emailKey($email);
            $queries = $this->identityChangeQueries;
            if ($queries->emailTaken($key, (string) $owner)) {
                throw new OperationFailed('account.email_unavailable');
            }
            $accounts->consumeConfirmationAction($now->format('Y-m-d H:i:s.u'), $action);
            $queries->email((string) $owner, $email, $key);
            $queries->revoke((string) $owner, $now->format('Y-m-d H:i:s.u'));
            $this->operationLog->record(
                'account.email_change',
                'success',
                $now,
                Identity::fromBytes((string) $account['public_uuid']),
                Identity::fromBytes((string) $account['public_uuid']),
            );
        });
    }

    /** @param array<string, mixed>|false $account
     * @phpstan-assert-if-true array<string, mixed> $account
     */
    private function active(array|false $account): bool
    {
        return false !== $account && 'user' === $account['kind'] && 'active' === $account['state']
            && null !== $account['activated_at'];
    }

    /** @param array<string, mixed>|false $action
     * @phpstan-assert-if-true array<string, mixed> $action
     */
    private function liveAction(
        array|false $action,
        ConfirmationToken $token,
        string $version,
        DateTimeImmutable $now,
    ): bool {
        return false !== $action && 'email-change' === $action['kind'] && null === $action['consumed_at']
            && null === $action['revoked_at']
            && $action['expires_at'] > $now->format('Y-m-d H:i:s.u')
            && (string) $action['security_version'] === $version
            && hash_equals((string) $action['token_hash'], $token->digest());
    }
}

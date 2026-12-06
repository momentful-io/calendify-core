<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\CaptchaInterface;
use Calendify\Core\Api\IdentityAccess\Dto\CaptchaAnswer;
use Calendify\Core\Api\IdentityAccess\Dto\ConfirmationMessage;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\PasswordRecoveryInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use Calendify\Core\Api\IdentityAccess\Value\Credential\ConfirmationToken;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\ConfirmationDelivery as ConfirmationDeliveryInterface;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Persistence\RecoveryQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\SecurityLimits;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/** Password transitions share current account and action locks, single-use proofs and all-session revocation. Mail follows commit.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class PasswordRecovery implements PasswordRecoveryInterface
{
    public function __construct(
        private PasswordHasherInterface $hasher,
        private ClockInterface $clock,
        private PasswordPolicy $passwords,
        private SecurityLimits $limits,
        private ConfirmationDeliveryInterface $delivery,
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private RecoveryQueries $recoveryQueries,
        private AccountQueries $accountQueries,
        private OperationLog $operationLog,
        private AccountReauthentication $accountReauthentication,
        private ?CaptchaInterface $captcha = null,
    ) {}

    public function request(
        #[SensitiveParameter] string $email,
        ClientAddress $address,
        ?CaptchaAnswer $captcha = null,
    ): void {
        $key = $this->requestKey($email, $address, $captcha);
        $message = $this->transactionManager->run(function () use ($key): ?ConfirmationMessage {
            $this->installationGuard->check();
            $row = $this->recoveryQueries->byEmail($key);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            // Record the generic request without addresses, selectors or asserted account attribution.
            $this->operationLog->record('account.reset_request', 'accepted', $now);
            if (!$this->eligible($row)) {
                return null;
            }
            $token = ConfirmationToken::issue();
            $expires = $now->modify('+24 hours');
            $this->recoveryQueries->insertReset(
                (string) $row['id'],
                (string) $row['security_version'],
                $token,
                $expires->format('Y-m-d H:i:s.u'),
            );

            return new ConfirmationMessage((string) $row['email'], $token, $expires, 'reset');
        });
        if (null !== $message) {
            $this->delivery->send($message);
        }
    }

    private function requestKey(
        #[SensitiveParameter] string $email,
        ClientAddress $address,
        ?CaptchaAnswer $captcha,
    ): string {
        try {
            if (\strlen($email) > 1024) {
                throw new InvalidInput('account.invalid_email');
            }
            $key = (new AccountKeys())->email($email);
            $this->limits->resetRequest($address, $key);
            $this->captcha?->verify(CaptchaPurpose::PasswordReset, $captcha, $address);

            return $key;
        } catch (InvalidArgumentException|LimitExceeded|DomainException $failure) {
            $result = $failure instanceof LimitExceeded ? 'limited' : 'invalid';
            $this->transactionManager->run(function () use ($result): void {
                $this->installationGuard->check();
                $this->operationLog->record('account.reset_request', $result, $this->clock->now());
            });
            throw $failure;
        }
    }

    /** @param array<string, mixed>|false $row
     * @phpstan-assert-if-true array<string, mixed> $row
     */
    private function eligible(array|false $row): bool
    {
        return false !== $row && 'user' === $row['kind'] && 'active' === $row['state'] && null !== $row['activated_at']
            && null !== $row['password_hash'];
    }

    public function reset(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
    ): void {
        $this->limits->resetConsumption($address);
        $proof = ConfirmationToken::parse($token);
        $this->transactionManager->run(function () use ($proof, $password): void {
            $this->installationGuard->check();
            $queries = $this->accountQueries;
            $id = $queries->confirmationAccountId($proof);
            if (false === $id) {
                throw new OperationFailed('reset.invalid_or_expired');
            }
            $account = $queries->lockConfirmationAccount($id);
            $action = $queries->lockConfirmationAction($proof, $id);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            if (!$this->eligible($account)
                || !$this->liveReset(
                    $action,
                    $proof,
                    (string) $account['security_version'],
                    $now,
                )) {
                throw new OperationFailed('reset.invalid_or_expired');
            }
            $this->passwords->validate($password, (string) $account['username'], (string) $account['email']);
            $queries->consumeConfirmationAction($now->format('Y-m-d H:i:s.u'), $action);
            $this->replace($account, $password, $now, 'account.password_reset');
        });
    }

    /** @param array<string, mixed>|false $action
     * @phpstan-assert-if-true array<string, mixed> $action
     */
    private function liveReset(
        array|false $action,
        ConfirmationToken $token,
        string $version,
        DateTimeImmutable $now,
    ): bool {
        return false !== $action && 'reset' === $action['kind'] && null === $action['consumed_at']
            && null === $action['revoked_at']
            && $action['expires_at'] > $now->format('Y-m-d H:i:s.u')
            && (string) $action['security_version'] === $version
            && hash_equals((string) $action['token_hash'], $token->digest());
    }

    /** @param array<string, mixed> $account */
    private function replace(
        array $account,
        #[SensitiveParameter] string $password,
        DateTimeImmutable $now,
        string $action,
    ): void {
        $this->recoveryQueries->replacePassword(
            (string) $account['id'],
            $this->hasher->hash($password),
            $now
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        );
        $this->operationLog->record(
            $action,
            'success',
            $now,
            Identity::fromBytes((string) $account['public_uuid']),
            Identity::fromBytes((string) $account['public_uuid']),
        );
    }

    public function change(
        AuthenticatedAccount $actor,
        #[SensitiveParameter] string $currentPassword,
        #[SensitiveParameter] string $newPassword,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): void {
        $this->limits->sensitiveAccount($address, (string) $actor->id);
        $this->transactionManager->run(function () use ($actor, $currentPassword, $newPassword, $providerProof): void {
            $this->installationGuard->check();
            $account = $this->accountReauthentication->lock(
                $actor,
                $currentPassword,
                SensitiveAccountAction::Password,
                $providerProof,
            );
            $this->passwords->validate($newPassword, (string) $account['username'], (string) $account['email']);
            $this->replace($account, $newPassword, $this->clock->now(), 'account.password_change');
        });
    }
}

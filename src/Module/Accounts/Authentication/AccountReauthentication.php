<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Authentication;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Social\ProviderProofGuard;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DomainException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/** Shared original password guard plus current one-use provider proof for social-only accounts.
 * Current authority, typed purpose/token and the proof consumer belong to this single reauthentication boundary.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class AccountReauthentication
{
    public function __construct(
        private PasswordHasherInterface $hasher,
        private ClockInterface $clock,
        private CurrentAccount $currentAccount,
        private AccountQueries $accountQueries,
        private ProviderProofGuard $providerProofGuard,
    ) {}

    /** @return array<string, mixed> Caller owns the transaction; account remains exclusively locked. */
    public function lock(
        AuthenticatedAccount $actor,
        #[SensitiveParameter] string $password,
        SensitiveAccountAction $purpose,
        ?ProviderReauthenticationToken $providerProof = null,
    ): array {
        $current = $this->currentAccount->lock($actor);
        $account = $this->accountQueries->lockConfirmationAccount($current['id']);
        if (null !== $actor->clientCredential || 'user' !== $current['kind'] || false === $account) {
            throw new AuthorizationDenied(
                $current['authority'],
                'account.reauthenticate',
                publicCode: 'account.reauthentication_failed',
            );
        }
        try {
            if (null !== $providerProof) {
                if ('' !== $password || null !== $account['password_hash']) {
                    throw new OperationFailed(
                        'account.reauthentication_failed',
                        failureKind: FailureKind::Authentication,
                        failureCode: 'authentication.invalid',
                    );
                }
                $this->providerProofGuard->consume($actor, $account, $providerProof, $purpose, $this->clock->now());
            } elseif (!$this->local($account, $password)) {
                throw new OperationFailed(
                    'account.reauthentication_failed',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
        } catch (DomainException) {
            throw new AuthorizationDenied(
                $current['authority'],
                'account.reauthenticate',
                publicCode: 'account.reauthentication_failed',
            );
        }
        $account['authority'] = $current['authority'];

        return $account;
    }

    /** @param array<string, mixed> $account */
    private function local(array $account, #[SensitiveParameter] string $password): bool
    {
        return null !== $account['password_hash'] && \strlen($password) <= 1024
            && $this->verified(
                (string) $account['password_hash'],
                $password,
            );
    }

    private function verified(#[SensitiveParameter] string $hash, #[SensitiveParameter] string $password): bool
    {
        try {
            return $this->hasher->verify($hash, $password);
        } catch (InvalidPasswordException) {
            return false;
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderProofGrant;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Payload\ProviderProofPayload;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeImmutable;
use DateTimeZone;

/** Core pending-slot/verified-proof transaction. Provider I/O never occurs inside it.
 * Concrete current-account, typed proof/identity/purpose, persistence and result types keep the complete boundary visible.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ProviderProofWorkflow
{
    public function __construct(
        private InstallationGuard $installationGuard,
        private TransactionManager $transactionManager,
        private ProviderProofQueries $providerProofQueries,
        private ProviderProofGuard $providerProofGuard,
        private CurrentAccount $currentAccount,
        private AccountQueries $accountQueries,
        private OperationLog $operationLog,
    ) {}

    /** @template T
     * @param callable(array<string, mixed>, list<array<string, mixed>>):T $read
     *
     * @return T
     */
    public function withLoginMethods(AuthenticatedAccount $actor, callable $read): mixed
    {
        return $this->transactionManager->read(function () use ($actor, $read): mixed {
            $this->installationGuard->check();
            $current = $this->currentAccount->read($actor);
            $account = $this->providerProofQueries->loginAccount((string) $current['id']);
            if (null !== $actor->clientCredential || 'user' !== $current['kind'] || false === $account) {
                throw new AuthorizationDenied(
                    $current['authority'],
                    'account.reauthenticate',
                    publicCode: 'account.reauthentication_failed',
                );
            }

            return $read($account, $this->providerProofQueries->methods((string) $account['id']));
        });
    }

    /** @param callable(string):void $enabled Verify the trusted configured transport before creating a slot. */
    public function begin(
        AuthenticatedAccount $actor,
        Identity $link,
        SensitiveAccountAction $purpose,
        string $version,
        DateTimeImmutable $now,
        callable $enabled,
    ): ProviderProofAttempt {
        return $this->transactionManager->run(
            function () use ($actor, $link, $purpose, $version, $now, $enabled): ProviderProofAttempt {
                $account = $this->current($actor, true);
                if ((string) $account['version'] !== $version) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                $store = $this->providerProofQueries;
                $source = $store->ownedLink((string) $account['id'], $link);
                if (false === $source) {
                    throw new OperationFailed(
                        'account.reauthentication_failed',
                        failureKind: FailureKind::Authentication,
                        failureCode: 'authentication.invalid',
                    );
                }
                $provider = (string) $source['provider_key'];
                $enabled($provider);
                $binding = new ProviderProofBinding(
                    $purpose, $provider, $link, hash('sha256', $provider . "\0" . (string) $source['subject']),
                    $actor->sessionFamily, $version,
                );
                $token = ProviderReauthenticationToken::issue();
                $store->insert(
                    (string) $account['id'],
                    $actor->securityVersion,
                    $token,
                    $this->expiry($now)->format('Y-m-d H:i:s.u'),
                    ProviderProofPayload::encode($binding),
                );
                $this->operationLog->record(
                    'account.reauthentication_start',
                    'accepted',
                    $now,
                    Identity::fromBytes((string) $account['public_uuid']),
                    $actor->id,
                );

                return new ProviderProofAttempt($actor, $binding, $token);
            },
        );
    }

    /** @return array<string, mixed> */
    private function current(AuthenticatedAccount $actor, bool $socialOnly): array
    {
        $this->installationGuard->check();
        $current = $this->currentAccount->lock($actor);
        $account = $this->accountQueries->lockConfirmationAccount($current['id']);
        if (null !== $actor->clientCredential || 'user' !== $current['kind'] || false === $account
            || ($socialOnly && null !== $account['password_hash'])) {
            throw new AuthorizationDenied(
                $current['authority'],
                'account.reauthenticate',
                publicCode: 'account.reauthentication_failed',
            );
        }

        return $account;
    }

    private function expiry(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimezone(new DateTimeZone('UTC'))->modify('+5 minutes');
    }

    public function pending(
        ProviderReauthenticationToken $token,
        string $provider,
        DateTimeImmutable $now,
        ?AuthenticatedAccount $currentActor = null,
    ): ProviderProofAttempt {
        $this->assertReady();
        $row = $this->providerProofQueries->candidate($token);
        if (false === $row) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $binding = ProviderProofPayload::decode((string) $row['payload']);
        $actor = new AuthenticatedAccount(
            Identity::fromBytes((string) $row['account_uuid']),
            (string) $row['security_version'],
            sessionFamily: $binding->family,
        );
        if ($binding->provider !== $provider || (null !== $currentActor && !$this->sameActor($actor, $currentActor))) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }
        $attempt = new ProviderProofAttempt($actor, $binding, $token);
        $this->transactionManager->run(function () use ($attempt, $now): void {
            $account = $this->current($attempt->actor, true);
            $this->pendingLocked($attempt, $account, $now);
        });

        return $attempt;
    }

    public function assertReady(): void
    {
        $this->installationGuard->check();
    }

    private function sameActor(AuthenticatedAccount $first, AuthenticatedAccount $second): bool
    {
        return null === $second->clientCredential && $first->id->bytes() === $second->id->bytes()
            && $first->securityVersion === $second->securityVersion
            && $first->sessionFamily?->bytes() === $second->sessionFamily?->bytes();
    }

    /** @param array<string, mixed> $account
     * @return array{action:array<string,mixed>,binding:ProviderProofBinding}
     */
    private function pendingLocked(ProviderProofAttempt $attempt, array $account, DateTimeImmutable $now): array
    {
        $slot = $this->providerProofGuard->locked(
            $attempt->actor,
            $account,
            $attempt->token,
            $attempt->binding->purpose,
            $now,
            false,
        );
        if (ProviderProofPayload::encode($slot['binding']) !== ProviderProofPayload::encode($attempt->binding)) {
            throw new OperationFailed(
                'account.reauthentication_failed',
                failureKind: FailureKind::Authentication,
                failureCode: 'authentication.invalid',
            );
        }

        return $slot;
    }

    public function prove(
        ProviderProofAttempt $attempt,
        ProviderIdentity $identity,
        DateTimeImmutable $now,
    ): ProviderProofGrant {
        return $this->transactionManager->run(function () use ($attempt, $identity, $now): ProviderProofGrant {
            $account = $this->current($attempt->actor, true);
            $slot = $this->pendingLocked($attempt, $account, $now);
            $binding = $slot['binding'];
            if ($identity->provider !== $binding->provider
                || !hash_equals(
                    $binding->subjectHash,
                    hash('sha256', $identity->provider . "\0" . $identity->subject()),
                )) {
                throw new OperationFailed(
                    'account.reauthentication_failed',
                    failureKind: FailureKind::Authentication,
                    failureCode: 'authentication.invalid',
                );
            }
            $verified = new ProviderProofBinding(
                $binding->purpose, $binding->provider, $binding->link, $binding->subjectHash,
                $binding->family, $binding->accountVersion, true,
            );
            $token = ProviderReauthenticationToken::issue();
            $expires = $this->expiry($now);
            $this->providerProofQueries->rotate(
                (string) $slot['action']['id'],
                $token,
                $expires->format('Y-m-d H:i:s.u'),
                ProviderProofPayload::encode($verified),
            );
            $this->operationLog->record(
                'account.reauthenticate',
                'success',
                $now,
                Identity::fromBytes((string) $account['public_uuid']),
                $attempt->actor->id,
            );

            return new ProviderProofGrant($token, $binding->purpose, $expires, $binding->accountVersion);
        });
    }

    public function failed(string $result, DateTimeImmutable $now): void
    {
        $this->operationLog->record('account.reauthenticate', $result, $now);
    }
}

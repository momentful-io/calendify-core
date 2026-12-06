<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderLinkResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderLinkBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\Dto\ProviderIdentity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Authentication\AccountReauthentication;
use Calendify\Core\Module\Accounts\Payload\ProviderLinkPayload;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Module\Accounts\Persistence\IdentityChangeQueries;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Module\Accounts\Persistence\SocialIdentityQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Own-account credential changes in one transaction; the target provider exchange stays outside it.
 * Explicit actor/proof/purpose/result, current account/security, persistence and clock/hasher types
 * describe this one security boundary rather than a second account writer or adapter policy.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ProviderLinkWorkflow
{
    public function __construct(
        private ClockInterface $clock,
        private InstallationGuard $installationGuard,
        private TransactionManager $transactionManager,
        private ProviderProofQueries $providerProofQueries,
        private SocialIdentityQueries $socialIdentityQueries,
        private CurrentAccount $currentAccount,
        private AccountQueries $accountQueries,
        private IdentityChangeQueries $identityChangeQueries,
        private OperationLog $operationLog,
        private AccountReauthentication $accountReauthentication,
    ) {}

    public function assertReady(): void
    {
        $this->installationGuard->check();
    }

    public function begin(
        AuthenticatedAccount $actor,
        string $provider,
        string $version,
        #[SensitiveParameter] string $password,
        ?ProviderReauthenticationToken $proof,
    ): ProviderLinkAttempt {
        return $this->transactionManager->run(
            function () use ($actor, $provider, $version, $password, $proof): ProviderLinkAttempt {
                $this->installationGuard->check();
                $account = $this->accountReauthentication->lock(
                    $actor,
                    $password,
                    SensitiveAccountAction::Link,
                    $proof,
                );
                $this->version($account, $version);
                // Bound existing state is complete; refuse rather than create an unmanageable method list.
                $this->providerProofQueries->methods((string) $account['id']);
                $binding = new ProviderLinkBinding($provider, $actor->sessionFamily, $version);
                $token = ProviderReauthenticationToken::issue();
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $this->providerProofQueries->insert(
                    (string) $account['id'],
                    $actor->securityVersion,
                    $token,
                    $now->modify('+5 minutes')->format('Y-m-d H:i:s.u'),
                    ProviderLinkPayload::encode($binding),
                );
                $this->operationLog->record(
                    'account.provider_link_start',
                    'accepted',
                    $now,
                    Identity::fromBytes((string) $account['public_uuid']),
                    $actor->id,
                );

                return new ProviderLinkAttempt($actor, $binding, $token);
            },
        );
    }

    /** @param array<string,mixed> $account */
    private function version(array $account, string $version): void
    {
        if ((string) $account['version'] !== $version) {
            throw new OperationFailed(
                'write.precondition_failed',
                failureKind: FailureKind::Precondition,
                failureCode: 'write.precondition_failed',
            );
        }
    }

    public function pending(
        ProviderReauthenticationToken $token,
        string $provider,
        ?AuthenticatedAccount $currentActor,
    ): ProviderLinkAttempt {
        $this->installationGuard->check();
        $row = $this->providerProofQueries->candidate($token);
        if (false === $row) {
            throw new OperationFailed('account.link_failed');
        }
        $binding = ProviderLinkPayload::decode((string) $row['payload']);
        $actor = new AuthenticatedAccount(
            Identity::fromBytes((string) $row['account_uuid']),
            (string) $row['security_version'],
            sessionFamily: $binding->family,
        );
        if ($binding->provider !== $provider || (null !== $currentActor && !$this->sameActor($actor, $currentActor))) {
            throw new OperationFailed('account.link_failed');
        }
        $attempt = new ProviderLinkAttempt($actor, $binding, $token);
        $this->transactionManager->run(function () use ($attempt): void {
            $this->pendingLocked($attempt, $this->current($attempt->actor));
        });

        return $attempt;
    }

    private function sameActor(AuthenticatedAccount $first, AuthenticatedAccount $second): bool
    {
        return null === $second->clientCredential && $first->id->bytes() === $second->id->bytes()
            && $first->securityVersion === $second->securityVersion
            && $first->sessionFamily?->bytes() === $second->sessionFamily?->bytes();
    }

    /** @param array<string,mixed> $account
     * @return array<string,mixed>
     */
    private function pendingLocked(ProviderLinkAttempt $attempt, array $account): array
    {
        $row = $this->providerProofQueries->locked((string) $account['id'], $attempt->token);
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        if (false === $row || null !== $row['consumed_at'] || null !== $row['revoked_at'] || $row['expires_at'] <= $now
            || (string) $row['security_version'] !== $attempt->actor->securityVersion) {
            throw new OperationFailed('account.link_failed');
        }
        $binding = ProviderLinkPayload::decode((string) $row['payload']);
        if (ProviderLinkPayload::encode($binding) !== ProviderLinkPayload::encode($attempt->binding)
            || $binding->family?->bytes() !== $attempt->actor->sessionFamily?->bytes()
            || $binding->accountVersion !== (string) $account['version']) {
            throw new OperationFailed('account.link_failed');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function current(AuthenticatedAccount $actor): array
    {
        $this->installationGuard->check();
        $current = $this->currentAccount->lock($actor);
        $account = $this->accountQueries->lockConfirmationAccount($current['id']);
        if (null !== $actor->clientCredential || 'user' !== $current['kind'] || false === $account) {
            throw new AuthorizationDenied(
                $current['authority'],
                'account.provider_link',
                publicCode: 'account.link_failed',
            );
        }

        return $account;
    }

    public function complete(ProviderLinkAttempt $attempt, ProviderIdentity $identity): ProviderLinkResult
    {
        return $this->transactionManager->run(function () use ($attempt, $identity): ProviderLinkResult {
            $account = $this->current($attempt->actor);
            $action = $this->pendingLocked($attempt, $account);
            if ($identity->provider !== $attempt->binding->provider) {
                throw new OperationFailed('account.link_failed');
            }
            $owner = (string) $account['id'];
            $queries = $this->socialIdentityQueries;
            $existing = $queries->identity($identity);
            if (false !== $existing && (string) $existing['account_id'] !== $owner) {
                throw new OperationFailed('account.provider_identity_in_use');
            }
            $changed = false === $existing;
            if ($changed) {
                $links = $this->providerProofQueries->methods($owner);
                if (\count($links) >= 1000) {
                    throw new OperationFailed('account.login_methods_limit');
                }
                $link = Identity::create();
                $queries->insert($link, $owner, $identity);
            } else {
                $link = Identity::fromBytes((string) $existing['public_uuid']);
            }
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $this->providerProofQueries->consume((string) $action['id'], $now->format('Y-m-d H:i:s.u'));
            if ($changed) {
                $this->changed($owner, $now);
            }
            $this->operationLog->record(
                'account.provider_link',
                $changed ? 'success' : 'unchanged',
                $now,
                $attempt->actor->id,
                $link,
            );

            return new ProviderLinkResult($link, $identity->provider, $changed);
        });
    }

    private function changed(string $owner, DateTimeImmutable $now): void
    {
        $this->socialIdentityQueries->changed($owner);
        $this->identityChangeQueries->revoke($owner, $now->format('Y-m-d H:i:s.u'));
    }

    /** @param list<string> $usable Configured current provider namespaces, never request fields. */
    public function unlink(
        AuthenticatedAccount $actor,
        Identity $link,
        string $version,
        #[SensitiveParameter] string $password,
        ?ProviderReauthenticationToken $proof,
        array $usable,
    ): void {
        $this->transactionManager->run(function () use ($actor, $link, $version, $password, $proof, $usable): void {
            $this->installationGuard->check();
            $account = $this->accountReauthentication->lock($actor, $password, SensitiveAccountAction::Unlink, $proof);
            $this->version($account, $version);
            $owner = (string) $account['id'];
            if (false === $this->providerProofQueries->ownedLink($owner, $link)) {
                throw new OperationFailed(
                    'resource.not_found',
                    failureKind: FailureKind::NotFound,
                    failureCode: 'resource.not_found',
                );
            }
            $links = $this->providerProofQueries->methods($owner);
            if (null === $account['password_hash'] && !$this->hasRemaining($links, $link, $usable)) {
                throw new OperationFailed('account.last_login_method');
            }
            $this->socialIdentityQueries->remove($owner, $link);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $this->changed($owner, $now);
            $this->operationLog->record('account.provider_unlink', 'success', $now, $actor->id, $link);
        });
    }

    /** @param list<array<string,mixed>> $links
     * @param list<string> $usable
     */
    private function hasRemaining(array $links, Identity $removed, array $usable): bool
    {
        foreach ($links as $link) {
            if ((string) $link['public_uuid'] !== $removed->bytes()
                && \in_array(
                    (string) $link['provider_key'],
                    $usable,
                    true,
                )) {
                return true;
            }
        }

        return false;
    }

    public function failed(string $result): void
    {
        $this->operationLog->record('account.provider_link', $result, $this->clock->now());
    }
}

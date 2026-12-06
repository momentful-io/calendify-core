<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Authentication\AccountReauthentication;
use Calendify\Core\Module\Accounts\Persistence\AdministrationQueries;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Module\Privacy\ErasurePrivateData;
use Calendify\Core\Module\Privacy\ErasureResourceDeletion;
use Calendify\Core\Module\Privacy\ErasureResources;
use Calendify\Core\Module\Privacy\ErasureRunDeletion;
use Calendify\Core\Module\Privacy\Media\ErasureOriginalCleanup;
use Calendify\Core\Module\Privacy\Persistence\AccountCleanupQueries;
use Calendify\Core\Module\Privacy\Persistence\ErasureAccountQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Security\SecurityLimits;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/** Reauthentication and all SQL erasure effects share one transaction.
 * The external success log and requested file cleanup follow commit; neither is replayed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AccountErasure implements AccountErasureInterface
{
    private ?ErasureOriginalCleanup $originals;
    /** @var array<string,AccountStateCleanup> */
    private array $cleanup;

    /** @param iterable<AccountStateCleanup> $cleanup */
    public function __construct(
        private ClockInterface $clock,
        private SecurityLimits $limits,
        private ErasureLog $log,
        private LoggerInterface $logger,
        private AccountCleanupQueries $accountCleanupQueries,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private ErasureAccountQueries $erasureAccountQueries,
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private AdministrationQueries $administrationQueries,
        private ErasureRunDeletion $erasureRunDeletion,
        private ErasureResourceDeletion $erasureResourceDeletion,
        private ErasurePrivateData $erasurePrivateData,
        private ErasureResources $resources,
        private AccountReauthentication $reauthentication,
        iterable $cleanup = [],
        private int $cleanupLimit = 100,
    ) {
        if ($cleanupLimit < 1 || $cleanupLimit > 1000) {
            throw new InvalidInput('erasure.invalid_cleanup_limit');
        }
        $registered = [];
        foreach ($cleanup as $participant) {
            $key = $participant->key();
            if (!preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/', $key) || isset($registered[$key])) {
                throw new InvalidInput('erasure.invalid_cleanup_registration');
            }
            $registered[$key] = $participant;
        }
        ksort($registered, SORT_STRING);
        $this->cleanup = $registered;
        $originals = $registered['calendify.media.originals.1'] ?? null;
        $this->originals = $originals instanceof ErasureOriginalCleanup ? $originals : null;
    }

    /** Explicit post-commit or CLI cleanup. Pending rows survive interrupted/failed file work. */
    public function cleanup(Identity $account, int $limit = 100): bool
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidInput('erasure.invalid_cleanup_limit');
        }
        $queries = $this->accountCleanupQueries;
        foreach ($queries->participants($account) as $key) {
            $participant = $this->cleanup[$key] ?? throw new OperationFailed('erasure.cleanup_registration_changed');
            if ($participant->erase($account, $limit)) {
                $queries->complete($account, $key);
            }
        }

        return [] === $queries->participants($account);
    }

    /** @param callable():array<string,mixed> $lockAccount */
    private function erase(Identity $subject, callable $lockAccount): AccountErasureResult
    {
        $this->transactionManager->runOnce(function () use ($subject, $lockAccount): void {
            $this->installationGuard->check();
            $account = $lockAccount();
            $this->ready();
            $internal = (string) $account['id'];
            $resources = $this->resources->capture($subject, $internal, null !== $this->originals);
            $administration = $this->administrationQueries;
            $administration->state($subject, 'erasing', $this->clock->now());
            if (!$administration->hasAdministrator()) {
                throw new OperationFailed('roles.last_administrator');
            }
            $this->prepareResources($subject, $internal, $resources);
            $this->erasureResourceDeletion->apply($subject, $resources);
            $this->erasurePrivateData->remove($subject);
            $this->accountCleanupQueries->enqueue($subject, array_keys($this->cleanup), $this->clock->now());
        });
        try {
            $recorded = $this->log->append($subject, $this->clock->now()) ? true : null;
        } catch (Throwable) {
            $recorded = false;
            $this->report('erasure.committed_log_write_failed');
        }
        try {
            $pending = !$this->cleanup($subject, $this->cleanupLimit);
        } catch (Throwable) {
            $pending = true;
            $this->report('erasure.file_cleanup_pending');
        }

        return new AccountErasureResult($pending, $recorded);
    }

    private function ready(): void
    {
        foreach ($this->cleanup as $participant) {
            $participant->assertReady();
        }
    }

    /** @param list<OwnershipTarget> $resources */
    private function prepareResources(Identity $subject, string $account, array $resources): void
    {
        $queries = $this->erasureAccountQueries;
        if ($queries->unresolved($account) || ($queries->uploadedOriginals($account) && null === $this->originals)) {
            throw new OperationFailed('erasure.original_or_ownership_reconciliation_required');
        }
        $this->erasureRunDeletion->preflight($account);
        $deleting = ['publisher' => [], 'publication' => [], 'media' => [], 'run' => []];
        foreach ($resources as $resource) {
            $deleting[$resource->kind][] = $resource->id;
        }
        if ([] !== $deleting['media'] && null === $this->originals) {
            throw new OperationFailed('erasure.original_cleanup_required');
        }
        $queries->releaseShared(
            $account,
            $deleting['publisher'],
            $deleting['publication'],
            $deleting['media'],
            $deleting['run'],
        );
        $this->originals?->reserve($subject, $account, deleting: $deleting['media']);
    }

    private function report(string $code): void
    {
        try {
            $this->logger->error($code);
        } catch (Throwable) {
            error_log($code);
        }
    }

    public function confirm(
        AuthenticatedAccount $actor,
        #[SensitiveParameter] string $password,
        ClientAddress $address,
        #[SensitiveParameter] ?ProviderReauthenticationToken $providerProof = null,
    ): AccountErasureResult {
        $this->limits->sensitiveAccount($address, (string) $actor->id);

        return $this->erase($actor->id, fn(): array
            => $this->reauthentication
            ->lock($actor, $password, SensitiveAccountAction::Erasure, $providerProof));
    }

    /** Explicit administrator action after restore, restricted to a retained erasure-log UUID. */
    public function eraseRestored(AuthenticatedAccount $administrator, Identity $subject): AccountErasureResult
    {
        return $this->erase($subject, function () use ($administrator, $subject): array {
            $accounts = $this->currentAccount->lockMany($administrator, [$subject]);
            $this->actionAccess->require($accounts[(string) $administrator->id]['authority'], CoreAction::RolesManage->value);

            if (!isset($this->log->accounts($this->clock->now())[(string) $subject])) {
                throw new OperationFailed('erasure.account_not_in_log');
            }
            $account = $this->erasureAccountQueries->account($subject);
            if (false === $account || 'user' !== $account['kind']) {
                throw new OperationFailed('erasure.restored_account_required');
            }

            return $account;
        });
    }
}

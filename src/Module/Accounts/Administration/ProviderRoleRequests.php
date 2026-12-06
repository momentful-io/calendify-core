<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Administration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequest;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequestPage;
use Calendify\Core\Api\IdentityAccess\ProviderRoleRequestsInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Accounts\Persistence\ProviderRoleRequestQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Explicit account approval, using the existing role grant/security fence.
 * The transaction coordinator keeps its security/value/SQL collaborators visible;
 * no application-to-application calls or nested transactions are introduced.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ProviderRoleRequests implements ProviderRoleRequestsInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TransactionManager $transactionManager,
        private ProviderRoleRequestQueries $providerRoleRequestQueries,
        private ActionAccess $actionAccess,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private SecurityQueries $securityQueries,
        private RoleGrantWorkflow $roleGrantWorkflow,
        private OperationLog $operationLog,
        private bool $acceptRequests = true,
        private int $dailyMaximum = 3,
    ) {
        if ($dailyMaximum < 1 || $dailyMaximum > 100) {
            throw new InvalidInput('provider.invalid_limit');
        }
    }

    public function request(AuthenticatedAccount $actor, #[SensitiveParameter] string $reason): ProviderRoleRequest
    {
        if (!mb_check_encoding($reason, 'UTF-8') || '' === trim($reason) || mb_strlen($reason, 'UTF-8') > 4000
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $reason)) {
            throw new InvalidInput('provider.invalid_reason');
        }

        return $this->transactionManager->run(function () use ($actor, $reason): ProviderRoleRequest {
            $account = $this->owner($actor);
            if (!$this->acceptRequests) {
                throw new OperationFailed('provider.requests_disabled');
            }
            $store = $this->providerRoleRequestQueries;
            $existing = $store->pending((string) $account['id']);
            if (false !== $existing) {
                return $this->view($existing);
            }
            if ($this->actionAccess->allows($account['authority'], CoreAction::PublisherCreate->value)) {
                throw new OperationFailed('provider.already_enabled');
            }
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            if ($store->recentCount((string) $account['id'], $now->modify('-1 day')) >= $this->dailyMaximum) {
                throw new OperationFailed('provider.request_limit');
            }
            $id = Identity::create();
            $store->insert($id, (string) $account['id'], $reason, $now);
            $this->operationLog->record('provider.request', 'success', $now, $account['authority'], $id);

            return $this->view($store->current($id, (string) $account['id']));
        });
    }

    /** @return array<string,mixed> */
    private function owner(AuthenticatedAccount $actor): array
    {
        $this->installationGuard->check();
        $account = $this->currentAccount->lock($actor);
        $this->human($actor, $account);

        return $account;
    }

    /** @param array<string,mixed> $account */
    private function human(AuthenticatedAccount $actor, array $account): void
    {
        if ('user' !== $account['kind'] || null !== $actor->clientCredential) {
            throw new AuthorizationDenied($account['authority'], 'provider.request');
        }
    }

    public function pending(
        AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
    ): ProviderRoleRequestPage {
        return $this->page($actor, true, $after, $limit);
    }

    private function page(
        AuthenticatedAccount $actor,
        bool $administrator,
        ?Identity $after,
        int $limit,
    ): ProviderRoleRequestPage {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('provider.invalid_page');
        }

        return $this->transactionManager->read(
            function () use ($actor, $administrator, $after, $limit): ProviderRoleRequestPage {
                $this->installationGuard->check();
                $account = $this->currentAccount->read($actor);
                if ($administrator) {
                    $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
                } else {
                    $this->human($actor, $account);
                }
                $rows = $this->providerRoleRequestQueries->page(
                    $administrator ? null : (string) $account['id'],
                    $after,
                    $limit,
                );
                $more = \count($rows) > $limit;
                $items = array_map($this->view(...), \array_slice($rows, 0, $limit));

                $last = end($items);

                return new ProviderRoleRequestPage($items, $more && false !== $last ? $last->id : null);
            },
        );
    }

    /** @param array<string,mixed>|false $row */
    private function view(#[SensitiveParameter] array|false $row): ProviderRoleRequest
    {
        if (false === $row) {
            throw new OperationFailed('provider.request_unavailable');
        }

        return new ProviderRoleRequest(
            Identity::fromBytes((string) $row['public_uuid']),
            Identity::fromBytes((string) $row['account_uuid']),
            (string) $row['state'],
            (string) $row['reason'],
            (string) $row['created_at'],
            null === $row['reviewed_at'] ? null : (string) $row['reviewed_at'],
        );
    }

    public function mine(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 25): ProviderRoleRequestPage
    {
        return $this->page($actor, false, $after, $limit);
    }

    public function withdraw(AuthenticatedAccount $actor, Identity $request): ProviderRoleRequest
    {
        return $this->transactionManager->run(function () use ($actor, $request): ProviderRoleRequest {
            $account = $this->owner($actor);
            $store = $this->providerRoleRequestQueries;
            $row = $store->current($request, (string) $account['id']);
            $this->requirePending($row);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $store->decide($request, 'withdrawn', null, $now);
            $this->operationLog->record('provider.withdraw', 'success', $now, $account['authority'], $request);

            return $this->view($store->current($request, (string) $account['id']));
        });
    }

    /** @param array<string,mixed>|false $row */
    private function requirePending(array|false $row): void
    {
        if (false === $row || 'pending' !== $row['state']) {
            throw new OperationFailed('provider.request_conflict');
        }
    }

    public function review(
        AuthenticatedAccount $actor,
        Identity $request,
        bool $approve,
        string $expectedRoleVersion,
    ): ProviderRoleRequest {
        return $this->transactionManager->run(
            function () use ($actor, $request, $approve, $expectedRoleVersion): ProviderRoleRequest {
                $this->installationGuard->check();
                $current = $this->currentAccount->read($actor);
                $this->actionAccess->require($current['authority'], CoreAction::RolesManage->value);
                $store = $this->providerRoleRequestQueries;
                $target = $store->target($request);
                $accounts = $this->currentAccount->lockPair($actor, $target ?? $actor->id);
                $this->actionAccess->require($accounts['actor']['authority'], CoreAction::RolesManage->value);
                $row = $store->current($request, (string) $accounts['target']['id']);
                $this->requirePending($row);
                if ('user' !== $accounts['target']['kind']) {
                    throw new OperationFailed('provider.invalid_target');
                }
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                if ($approve) {
                    $role = ($this->securityQueries)->namedRole('calendify.provider')
                        ?: throw new OperationFailed(
                            'roles.not_found',
                        );
                    $this->roleGrantWorkflow->assign(
                        $accounts['actor']['authority'],
                        (string) $accounts['target']['id'],
                        Identity::fromBytes((string) $role['public_uuid']),
                        $expectedRoleVersion,
                        RoleScope::global(),
                        $now,
                    );
                }
                $store->decide($request, $approve ? 'approved' : 'rejected', (string) $accounts['actor']['id'], $now);
                $this->operationLog->record(
                    'provider.review',
                    $approve ? 'approved' : 'rejected',
                    $now,
                    $accounts['actor']['authority'],
                    $request,
                );

                return $this->view($store->current($request, (string) $accounts['target']['id']));
            },
        );
    }
}

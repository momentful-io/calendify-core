<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Administration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\IdentityAccess\AccountAdministrationInterface;
use Calendify\Core\Api\IdentityAccess\Dto\ManagedAccount;
use Calendify\Core\Api\IdentityAccess\Dto\ManagedAccountPage;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Accounts\Persistence\AdministrationQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/** Current restricted account administration; adapters never change account rows.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class AccountAdministration implements AccountAdministrationInterface
{
    public function __construct(
        private ClockInterface $clock,
        private OperationLog $operationLog,
        private TransactionManager $transactionManager,
        private AdministrationQueries $administrationQueries,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
    ) {}

    public function accounts(AuthenticatedAccount $actor, ?Identity $after = null, int $limit = 25): ManagedAccountPage
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidInput('account.invalid_page');
        }

        return $this->transactionManager->read(function () use ($actor, $after, $limit): ManagedAccountPage {
            $this->operator($actor);
            $rows = $this->administrationQueries->accounts($after, $limit);
            $more = \count($rows) > $limit;
            $items = array_map($this->view(...), \array_slice($rows, 0, $limit));
            $last = end($items);

            return new ManagedAccountPage($items, $more && false !== $last ? $last->id : null);
        });
    }

    private function operator(AuthenticatedAccount $actor): void
    {
        $this->installationGuard->check();
        $account = $this->currentAccount->read($actor);
        $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
    }

    public function state(
        AuthenticatedAccount $actor,
        Identity $id,
        string $expectedVersion,
        bool $enabled,
        #[SensitiveParameter] string $reason,
    ): ManagedAccount {
        $this->reason($reason);

        return $this->transactionManager->run(
            function () use ($actor, $id, $expectedVersion, $enabled, $reason): ManagedAccount {
                $this->installationGuard->check();
                $accounts = $this->currentAccount->lockMany($actor, [$id]);
                $current = $accounts[(string) $actor->id];
                $this->actionAccess->require($current['authority'], CoreAction::RolesManage->value);
                $store = $this->administrationQueries;
                $target = $store->account($id);
                $before = $this->view($target);
                if ($expectedVersion !== $before->version) {
                    throw new OperationFailed(
                        'write.precondition_failed',
                        failureKind: FailureKind::Precondition,
                        failureCode: 'write.precondition_failed',
                    );
                }
                if (null === $target['activated_at'] || !\in_array($before->state, ['active', 'blocked'], true)) {
                    throw new OperationFailed('account.activation_required');
                }
                $state = $enabled ? 'active' : 'blocked';
                if ($state === $before->state) {
                    return $before;
                }
                $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
                $store->state($id, $state, $now);
                if (!$store->hasAdministrator()) {
                    throw new OperationFailed('roles.last_administrator');
                }
                $result = $this->view($store->account($id));
                $this->operationLog->record(
                    'account.status',
                    $state,
                    $now,
                    $current['authority'],
                    $id,
                    $reason,
                    $result->version,
                );

                return $result;
            },
        );
    }

    private function reason(#[SensitiveParameter] string $reason): void
    {
        if ('' === trim($reason) || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') > 1000
            || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
            throw new InvalidInput('account.invalid_reason');
        }
    }

    public function account(AuthenticatedAccount $actor, Identity $id): ManagedAccount
    {
        return $this->transactionManager->read(function () use ($actor, $id): ManagedAccount {
            $this->operator($actor);

            return $this->view($this->administrationQueries->account($id));
        });
    }

    /** @param array<string,mixed>|false $row
     * @phpstan-assert array<string,mixed> $row
     */
    private function view(array|false $row): ManagedAccount
    {
        if (false === $row) {
            throw new OperationFailed('account.not_found');
        }

        return new ManagedAccount(
            Identity::fromBytes((string) $row['public_uuid']),
            (string) $row['username'],
            (string) $row['kind'],
            (string) $row['state'],
            (string) $row['version'],
        );
    }
}

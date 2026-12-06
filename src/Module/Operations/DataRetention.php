<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Operations\DataRetentionInterface;
use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Operations\Persistence\RetentionQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** Bounded operator cleanup. A later longer retention policy does not revive expired data.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class DataRetention implements DataRetentionInterface
{
    public function __construct(
        private ClockInterface $clock,
        private RetentionQueries $retentionQueries,
        private TransactionManager $transactionManager,
        private InstallationGuard $installationGuard,
        private CurrentAccount $currentAccount,
        private ActionAccess $actionAccess,
        private OperationLog $operationLog,
    ) {}

    public function policy(): RetentionPolicy
    {
        return $this->retentionQueries->policy();
    }

    public function purgeOwnershipOffers(AuthenticatedAccount $actor, int $limit = 1000): array
    {
        if ($limit < 1 || $limit > 10000) {
            throw new InvalidInput('retention.invalid_limit');
        }

        return $this->transactionManager->run(function () use ($actor, $limit): array {
            $this->installationGuard->check();
            $account = $this->currentAccount->read($actor);
            $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $result = $this->retentionQueries->purgeOwnershipOffers($now, $limit);
            $this->operationLog->record('retention.ownership_offers_purge', 'success', $now, $account['authority']);

            return $result;
        });
    }

    public function purgeProviderProofs(AuthenticatedAccount $actor, int $limit = 1000): array
    {
        if ($limit < 1 || $limit > 10000) {
            throw new InvalidInput('retention.invalid_limit');
        }

        return $this->transactionManager->run(function () use ($actor, $limit): array {
            $this->installationGuard->check();
            $account = $this->currentAccount->read($actor);
            $this->actionAccess->require($account['authority'], CoreAction::RolesManage->value);
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $result = $this->retentionQueries->purgeProviderProofs($now, $limit);
            $this->operationLog->record('retention.provider_proofs_purge', 'success', $now, $account['authority']);

            return $result;
        });
    }
}

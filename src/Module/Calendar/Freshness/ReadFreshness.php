<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Calendar\Freshness;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Module\Calendar\Persistence\FreshnessQueries;
use Calendify\Core\Module\Time\RuleRegistry;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Operation\OperationScope;
use Doctrine\DBAL\Connection;
use LogicException;

/** Enforce freshness without SQL interception or an ordinary global writer lock.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class ReadFreshness
{
    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private ReadPolicy $readPolicy,
        private FreshnessQueries $freshnessQueries,
        private InstallationGuard $installationGuard,
    ) {}

    /** Privileged installer only; repeat installation preserves coordination and disposable state. */
    public function initialize(): void
    {
        $this->requireTransaction();
        if (false === $this->freshnessQueries->lockFreshness()) {
            $this->freshnessQueries->insertFreshness();
        }
    }

    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('write.transaction_required');
        }
    }

    /** Read trusted configuration and maintenance state; ordinary admission does not lock it. */
    public function acquire(?ReadPolicy $override = null): ReadFreshnessState
    {
        $state = $this->state(false);

        return null === $override ? $state : $state->withPolicy($override);
    }

    private function state(bool $maintenance): ReadFreshnessState
    {
        $operation = $this->operationScope->current();
        $row = null !== $operation?->readFreshness ? $operation->readFreshness
            : ($this->freshnessQueries)->freshnessState();
        if (false === $row) {
            throw new OperationFailed(
                'installation.read_freshness_unavailable',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        if ((bool) $row['maintenance'] && !$maintenance) {
            throw new OperationFailed(
                'installation.read_freshness_maintenance',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        if (null !== $operation) {
            $operation->readFreshness = $row;
        }
        $policy = $this->configuration();

        return new ReadFreshnessState(
            $policy->freshness,
            (string) $row['epoch'],
            (string) $row['seal_key'],
            $policy->pagination,
            $policy->checkOverride ? $policy->checks : null,
        );
    }

    /** Return trusted application configuration without querying or mutating SQL state. */
    public function configuration(): ReadPolicy
    {
        return $this->readPolicy;
    }

    /** Privileged CLI reconstruction only; this does not bypass publication authorization. */
    public function forMaintenance(?ReadPolicy $policies = null): ReadFreshnessState
    {
        $state = $this->state(true);

        return null === $policies ? $state : $state->withPolicy($policies);
    }

    public function environment(RuleRegistry $providers): string
    {
        $time = $this->installationGuard->checkTemporal();
        $encoded = self::fixedEnvironment($time);
        $providers->preparationVersions();

        return $encoded;
    }

    public static function fixedEnvironment(string $timeVersion): string
    {
        return hash('sha256', 'authoritative-fixed/4:' . $timeVersion . ':calendify.fixed/1/0.1', true);
    }
}

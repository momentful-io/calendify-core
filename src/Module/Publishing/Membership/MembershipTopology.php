<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Membership;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Publishing\Persistence\MembershipQueries;
use Calendify\Core\Module\Publishing\Persistence\TopologyLock;
use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Doctrine\DBAL\Connection;

/** Classify immutable child kind; unauthorized clients never enter the global writer lock.
 * @internal
 */
final readonly class MembershipTopology
{
    public function __construct(
        private Connection $connection,
        private MembershipQueries $membershipQueries,
        private Transactions $transactionManager,
        private MembershipAccess $membershipAccess,
        private int $timeoutSeconds = 1,
    ) {}

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function remove(
        AuthenticatedAccount $actor,
        Identity $collection,
        Identity $placement,
        callable $operation,
    ): mixed {
        $uuid = $this->membershipQueries->topologyPlacementChild($collection, $placement);

        return $this->attach(
            $actor,
            $collection,
            false === $uuid ? null : Identity::fromBytes((string) $uuid),
            $operation,
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function attach(
        AuthenticatedAccount $actor,
        Identity $collection,
        ?Identity $child,
        callable $operation,
    ): mixed {
        $kind = null === $child ? false : ($this->membershipQueries)->topologyChildKind($child);
        if ('collection' !== $kind) {
            return $this->transactionManager->run($operation);
        }
        // This preflight releases every SQL lock before waiting for topology.
        // The actual operation repeats all current authority/version checks inside the lock.
        $this->transactionManager->run(fn() => $this->membershipAccess->lock($actor, $collection, $child));

        return (new TopologyLock($this->connection, $this->timeoutSeconds))->run(
            fn() => $this->transactionManager->run($operation),
        );
    }
}

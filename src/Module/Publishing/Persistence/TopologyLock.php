<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Persistence;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use LogicException;

/** Connection-scoped: acquire outside a transaction; release after commit/rollback/retries.
 * @internal
 */
final readonly class TopologyLock
{
    public function __construct(private Connection $connection, private int $timeoutSeconds = 1)
    {
        if ($timeoutSeconds < 0 || $timeoutSeconds > 5) {
            throw new InvalidInput('composition.invalid_limits');
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('topology.requires_outside_transaction');
        }
        $uuid = $this->connection->fetchOne('SELECT namespace_uuid FROM ' . Tables::CORE_INSTALLATION . ' WHERE id=1');
        if (false === $uuid) {
            throw new OperationFailed(
                'installation.missing',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $key = 'calendify:' . Identity::fromBytes((string) $uuid) . ':topology';
        if (1 !== (int) $this->connection->fetchOne(
            'SELECT GET_LOCK(?,?)',
            [$key, $this->timeoutSeconds],
            [ParameterType::STRING, ParameterType::INTEGER],
        )) {
            throw new OperationFailed('composition.busy');
        }
        try {
            return $operation();
        } finally {
            if (1 !== (int) $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key])) {
                throw new EnvironmentFailure('composition.lock_release_failed');
            }
        }
    }
}

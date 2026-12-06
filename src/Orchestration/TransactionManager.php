<?php

declare(strict_types=1);

namespace Calendify\Core\Orchestration;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Module\Calendar\Preparation\CandidateOrderMaintenance;
use Calendify\Core\Module\Calendar\Preparation\ClassificationMaintenance;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LogicException;
use Throwable;

/** Retry database work only. Delivery and external effects follow commit. runOnce protects durable file reservations without replaying external effects. Ordinary reads use operation scope without a SQL transaction.
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 *
 * @internal
 */
final readonly class TransactionManager
{
    private const int MAX_RETRIES = 2;
    private const int MIN_BACKOFF_MICROSECONDS = 1000;
    private const int MAX_BACKOFF_MICROSECONDS = 15000;

    private const array NATIVE_INTERRUPTION_CODES = [188, 1969, 3024];

    public function __construct(
        private Connection $connection,
        private OperationScope $operationScope,
        private OperationLog $operationLog,
        private CandidateOrderMaintenance $candidateMaintenance,
        private ClassificationMaintenance $classificationMaintenance,
    ) {}

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed
    {
        return $this->execute($work, true);
    }

    /** @template T
     * @param callable():T $work
     *
     * @return T
     */
    private function execute(callable $work, bool $retry, bool $currentRead = false): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('transaction.requires_outermost');
        }
        for ($attempt = 0; ; ++$attempt) {
            $this->beginOperationScope($currentRead);
            try {
                $result = $this->connection->transactional(function () use ($work): mixed {
                    $result = $work();
                    $this->flushDerivedChanges();

                    return $result;
                });
            } catch (AuthorizationDenied|AuthenticationDenied $failure) {
                $this->operationLog->rolledBack();
                $log = $this->operationLog;
                if ($failure instanceof AuthenticationDenied) {
                    $log->authenticationDenied();
                } else {
                    $log->denied($failure->action, $failure->actor, $failure->resource);
                }
                throw $failure;
            } catch (RetryableException|UniqueConstraintViolationException $failure) {
                $this->operationLog->rolledBack();
                if (!$retry || $attempt >= self::MAX_RETRIES) {
                    throw $this->nativeFailure($failure, $currentRead);
                }
                usleep(random_int(self::MIN_BACKOFF_MICROSECONDS, self::MAX_BACKOFF_MICROSECONDS));
                continue;
            } catch (Throwable $failure) {
                $this->operationLog->rolledBack();
                throw $this->nativeFailure($failure, $currentRead);
            } finally {
                $this->operationScope->end();
            }
            $this->operationLog->committed();

            return $result;
        }
    }

    /** Initialize attempt-local context/logging and optional next-transaction isolation, not SQL BEGIN. */
    private function beginOperationScope(bool $currentRead): void
    {
        if ($currentRead) {
            ReaderConnection::prepareCurrentRead($this->connection);
        }
        $this->operationLog->begin();
        $this->operationScope->begin();
    }

    /** Flush candidate changes before classifications within the owning write transaction. */
    private function flushDerivedChanges(): void
    {
        $metadata = $this->operationScope->current();
        if ([] !== ($metadata->candidateChanges ?? [])) {
            $this->candidateMaintenance->flush();
        }
        if ([] !== ($metadata->classificationChanges ?? [])) {
            $this->classificationMaintenance->flush();
        }
    }

    /** Native interruption refuses a recovery read as Incomplete, or a rolled-back mutation as Unavailable. */
    private function nativeFailure(Throwable $failure, bool $currentRead): Throwable
    {
        if ($failure instanceof DriverException
            && \in_array((int) $failure->getCode(), self::NATIVE_INTERRUPTION_CODES, true)) {
            return new OperationFailed(
                $currentRead ? 'evaluation.incomplete' : 'operation.unavailable', previous: $failure,
                failureKind: $currentRead ? FailureKind::Incomplete : FailureKind::Unavailable,
                failureCode: $currentRead ? 'evaluation.incomplete' : 'operation.unavailable',
            );
        }

        return $failure;
    }

    /**
     * A durable reservation must already retain any external effect after rollback.
     *
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public function runOnce(callable $work): mixed
    {
        return $this->execute($work, false);
    }

    /** Ordinary reads use autocommit SELECTs. Metadata is operation-local, not a frozen database view.
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public function read(callable $work): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('transaction.requires_outermost');
        }
        if (null !== $this->operationScope->current()) {
            return $work();
        }
        $this->operationScope->begin();
        try {
            return $work();
        } catch (AuthenticationDenied $failure) {
            $this->operationLog->authenticationDenied();
            throw $failure;
        } catch (AuthorizationDenied $failure) {
            $this->operationLog->denied($failure->action, $failure->actor, $failure->resource);
            throw $failure;
        } catch (DriverException $failure) {
            // A returned native deadline is explicit incomplete work, never an empty result.
            // This does not bound storage-engine timer delivery or retry the failed read.
            if (\in_array((int) $failure->getCode(), self::NATIVE_INTERRUPTION_CODES, true)) {
                throw new OperationFailed(
                    'evaluation.incomplete',
                    previous: $failure,
                    failureKind: FailureKind::Incomplete,
                    failureCode: 'evaluation.incomplete',
                );
            }
            throw $failure;
        } finally {
            $this->operationScope->end();
        }
    }

    /** Separate authorized derived-write transaction using current source admission.
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public function recover(callable $work): mixed
    {
        return $this->execute($work, true, currentRead: true);
    }
}

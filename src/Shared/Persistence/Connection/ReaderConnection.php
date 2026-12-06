<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Persistence\Connection;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Throwable;

/** One operational timeout per physical connection, plus safe operation correlation metadata.
 * MySQL limits SELECT execution; MariaDB limits statements; neither setting qualifies response targets.
 *
 * @internal
 */
final class ReaderConnection extends Connection implements AuditCorrelationInterface
{
    private ?DriverConnection $initializedConnection = null;
    private ?int $statementTimeoutMilliseconds = null;
    private ?string $auditCorrelation = null;

    /** Return the existing supported nested share-lock syntax without changing session policy. */
    public static function nestedShareLock(Connection $connection): string
    {
        if (!$connection->isTransactionActive()) {
            return '';
        }

        return $connection->getDatabasePlatform() instanceof MariaDBPlatform ? 'LOCK IN SHARE MODE NOWAIT'
            : 'FOR SHARE NOWAIT';
    }

    /** Ordinary SELECTs do not lock; write/recovery callers retain their shared fence. */
    public static function shareLock(Connection $connection): string
    {
        return $connection->isTransactionActive() ? 'LOCK IN SHARE MODE' : '';
    }

    /** Current-lock source admission must not inherit an earlier consistent-read snapshot.
     * Applies to the next transaction only, including a retry; session/writer isolation remains configured.
     */
    public static function prepareCurrentRead(Connection $connection): void
    {
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    /** Return safe operation metadata without reading SQL or granting authority. */
    public function auditCorrelation(): ?string
    {
        return $this->auditCorrelation;
    }

    /** Run a nested metadata scope and restore its predecessor on success or failure.
     * @template T
     *
     * @param callable():T $work
     *
     * @return T
     */
    public function withAuditCorrelation(string $correlation, callable $work): mixed
    {
        $previous = $this->auditCorrelation;
        $this->setAuditCorrelation($correlation);
        try {
            return $work();
        } finally {
            $this->auditCorrelation = $previous;
        }
    }

    /** Bind a validated operation identifier without changing database session settings. */
    public function setAuditCorrelation(?string $correlation): void
    {
        if (null !== $correlation && !preg_match('/\A[a-f0-9]{32}\z/', $correlation)) {
            throw new InvalidInput('audit.invalid_correlation');
        }
        $this->auditCorrelation = $correlation;
    }

    /** Initialize each physical connection once, including an explicit reconnect. */
    protected function connect(): DriverConnection
    {
        if (null === $this->statementTimeoutMilliseconds) {
            /** @var array<string,mixed> $parameters Trusted Core options extend DBAL's connection parameters. */
            $parameters = $this->getParams();
            $timeout = $parameters['calendify_statement_timeout_ms'] ?? 5000;
            if (!is_int($timeout) || $timeout < 0 || $timeout > 600000) {
                throw new InvalidInput('database.invalid_statement_timeout');
            }
            $this->statementTimeoutMilliseconds = $timeout;
        }
        $connection = parent::connect();
        if ($connection === $this->initializedConnection) {
            return $connection;
        }
        // Platform discovery may ask this wrapper for its server version recursively.
        $this->initializedConnection = $connection;
        try {
            $platform = $this->getDatabasePlatform();
            $timeout = $this->statementTimeoutMilliseconds;
            $sql = match (true) {
                $platform instanceof MariaDBPlatform => 'SET SESSION max_statement_time = ' . sprintf(
                    '%d.%03d',
                    intdiv($timeout, 1000),
                    $timeout % 1000,
                ),
                $platform instanceof AbstractMySQLPlatform => 'SET SESSION max_execution_time = ' . $timeout,
                default => throw new InvalidInput('installation.unsupported_driver'),
            };
            $connection->exec($sql);
        } catch (Throwable $failure) {
            $this->initializedConnection = null;
            parent::close();
            throw $failure;
        }

        return $connection;
    }

    /** Release the native handle so a reconnect receives a fresh initialization. */
    public function close(): void
    {
        $this->initializedConnection = null;
        parent::close();
    }
}

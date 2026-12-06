<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Orchestration\TransactionManager as Transactions;
use Calendify\Core\Shared\DependencyInjection\ConnectionFactory;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReaderConnectionTest extends TestCase
{
    private ReaderConnection $connection;

    /** @return iterable<string, array{string}> */
    public static function lockingReads(): iterable
    {
        yield 'shared' => ['LOCK IN SHARE MODE'];
        yield 'exclusive' => ['FOR UPDATE'];
    }

    /** @return iterable<string,array{string,list<int>}> */
    public static function nativeReadFailures(): iterable
    {
        yield 'native timeout' => ['SELECT 1 WHERE SLEEP(0.2)=0', [1969, 3024]];
        // Reproduce the backend code observed in the mixed offer without depending on its rare FTS timing.
        yield 'native engine interrupt' => [
            "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=188, MESSAGE_TEXT='synthetic native interrupt'",
            [188],
        ];
    }

    /** @return iterable<string, array{bool}> */
    public static function closingModes(): iterable
    {
        yield 'facade closed while driver executes' => [false];
        yield 'own synthetic backend session disconnected' => [true];
    }

    public function testPlainDbalReadRetainsLibraryCompatibility(): void
    {
        $plain = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            self::assertSame(
                1,
                InjectedServices::make(Transactions::class, [$plain])->read(function () use ($plain): int {
                    self::assertFalse($plain->isTransactionActive());

                    return (int) $plain->fetchOne('SELECT 1');
                }),
            );
            self::assertSame(2, InjectedServices::make(Transactions::class, [$plain])->read(static fn(): int => 2));
            self::assertFalse($plain->isTransactionActive());
        } finally {
            $plain->close();
        }
    }

    public function testOrdinaryReadsPreserveUnrelatedSessionSettings(): void
    {
        $before = $this->connection->fetchOne('SELECT @@SESSION.group_concat_max_len');
        self::assertSame(
            1,
            InjectedServices::make(Transactions::class, [$this->connection])->read(
                fn(): int => (int) $this->connection->fetchOne('SELECT 1'),
            ),
        );
        self::assertSame($before, $this->connection->fetchOne('SELECT @@SESSION.group_concat_max_len'));
    }

    #[DataProvider('lockingReads')]
    public function testLockedRowsRefuseWithoutReturningIncompleteDataAndConnectionRecovers(string $clause): void
    {
        $holder = SyntheticDatabase::connect();
        $holder->beginTransaction();
        $holder->fetchOne('SELECT id FROM core_installation WHERE id=1 FOR UPDATE');
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $before = $this->timerMilliseconds();
        try {
            try {
                InjectedServices::make(Transactions::class, [$this->connection])->read(
                    fn() => $this->connection->fetchOne('SELECT id FROM core_installation WHERE id=1 ' . $clause),
                );
                self::fail('An occupied row must refuse instead of returning an incomplete result.');
            } catch (RetryableException $failure) {
                self::assertInstanceOf(DriverException::class, $failure);
            }
        } finally {
            $holder->rollBack();
            $holder->close();
        }
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame($before, $this->timerMilliseconds());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT id FROM core_installation WHERE id=1'));
    }

    private function timerMilliseconds(): float
    {
        $maria = $this->connection->getDatabasePlatform() instanceof MariaDBPlatform;
        $value = (float) $this->connection->fetchOne(
            'SELECT @@SESSION.' . ($maria ? 'max_statement_time' : 'max_execution_time'),
        );

        return $maria ? $value * 1000 : $value;
    }

    public function testEveryStatementUsesTheConfiguredConnectionTimeout(): void
    {
        $before = $this->timerMilliseconds();
        $this->connection->fetchNumeric('SELECT SLEEP(0.050), 1');
        self::assertSame(5000.0, $before);
        self::assertSame($before, $this->timerMilliseconds());
    }

    /** @param list<int> $codes */
    #[DataProvider('nativeReadFailures')]
    public function testReturnedNativeReadInterruptionIsIncompleteAndTheConnectionRemainsUsable(
        string $statement,
        array $codes,
    ): void {
        $connection = SyntheticDatabase::connect(statementTimeoutMilliseconds: 50);
        try {
            try {
                InjectedServices::make(Transactions::class, [$connection])->read(
                    fn() => $connection->fetchOne($statement),
                );
                self::fail('A timed-out read must not return success or an empty result.');
            } catch (DomainException $failure) {
                self::assertSame('evaluation.incomplete', $failure->getMessage());
                self::assertInstanceOf(DriverException::class, $failure->getPrevious());
                self::assertContains((int) $failure->getPrevious()->getCode(), $codes);
            }
            self::assertFalse($connection->isTransactionActive());
            self::assertNull(
                InjectedServices::service($connection, OperationScope::class, 'calendify.core.operation_scope')
                    ->current(),
            );
            self::assertSame(
                1,
                InjectedServices::make(Transactions::class, [$connection])->read(
                    fn(): int => (int) $connection->fetchOne('SELECT 1'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testPreparedReadsAndLiteralLockNamesPreserveNativePolicy(): void
    {
        $before = $this->timerMilliseconds();
        $statement = $this->connection->prepare('SELECT ? value');
        $statement->bindValue(1, 'FOR UPDATE');
        self::assertSame('FOR UPDATE', $statement->executeQuery()->fetchOne());
        self::assertSame('SKIP LOCKED', $this->connection->fetchOne('SELECT ? value', ['SKIP LOCKED']));
        self::assertSame($before, $this->timerMilliseconds());
    }

    public function testExplicitCloseReinitializesTheNativePolicyOnTheNextOperation(): void
    {
        $old = $this->connection->fetchOne('SELECT CONNECTION_ID()');
        $this->connection->close();
        self::assertFalse($this->connection->isConnected());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT 1'));
        self::assertNotSame($old, $this->connection->fetchOne('SELECT CONNECTION_ID()'));
        self::assertSame(5000.0, $this->timerMilliseconds());
    }

    public function testASecondConnectionCannotChangeTheFirstConnectionsNativeTimeout(): void
    {
        $other = ConnectionFactory::connect('mysql://root@127.0.0.1:3306', statementTimeoutMilliseconds: 1234);
        try {
            self::assertSame(5000.0, $this->timerMilliseconds());
            $maria = $other->getDatabasePlatform() instanceof MariaDBPlatform;
            $value = (float) $other->fetchOne(
                'SELECT @@SESSION.' . ($maria ? 'max_statement_time' : 'max_execution_time'),
            );
            self::assertSame(1234.0, $maria ? $value * 1000 : $value);
        } finally {
            $other->close();
        }
        self::assertSame(5000.0, $this->timerMilliseconds());
    }

    #[DataProvider('closingModes')]
    public function testClosedOrDisconnectedNativeHandlesRecoverThroughExplicitReconnect(bool $disconnectBackend): void
    {
        $victim = SyntheticDatabase::connect();
        $thread = (string) $victim->fetchOne('SELECT CONNECTION_ID()');
        self::assertMatchesRegularExpression('/\\A[1-9][0-9]*\\z/', $thread);
        try {
            if ($disconnectBackend) {
                $this->connection->executeStatement('KILL CONNECTION ' . $thread);
                try {
                    $victim->fetchOne('SELECT 42');
                    self::fail('The disconnected native handle must report a database failure.');
                } catch (DriverException $failure) {
                    self::assertContains($failure->getCode(), [2006, 2013]);
                }
            }
            $victim->close();
            self::assertFalse($victim->isConnected());
            self::assertSame(1, (int) $victim->fetchOne('SELECT 1'));
            self::assertNotSame($thread, (string) $victim->fetchOne('SELECT CONNECTION_ID()'));
        } finally {
            $victim->close();
        }
    }

    protected function setUp(): void
    {
        $connection = SyntheticDatabase::recreate();
        self::assertInstanceOf(ReaderConnection::class, $connection);
        $this->connection = $connection;
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }
}

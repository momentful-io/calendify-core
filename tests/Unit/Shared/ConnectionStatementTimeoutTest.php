<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Unit\Shared;

use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\ServerVersionProvider;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionStatementTimeoutTest extends TestCase
{
    /** Supply both supported native timeout syntaxes and exact millisecond conversion.
     * @return iterable<string,array{AbstractPlatform,int,string}>
     */
    public static function platforms(): iterable
    {
        yield 'MySQL' => [new MySQL80Platform(), 5123, 'SET SESSION max_execution_time = 5123'];
        yield 'MariaDB' => [new MariaDBPlatform(), 5123, 'SET SESSION max_statement_time = 5.123'];
        yield 'explicit off' => [new MySQL80Platform(), 0, 'SET SESSION max_execution_time = 0'];
    }

    #[DataProvider('platforms')]
    public function testTimeoutIsSetOncePerPhysicalConnectionAndNeverResetPerStatement(
        AbstractPlatform $platform,
        int $timeout,
        string $setting,
    ): void {
        $statements = [];
        $connections = 0;
        $driver = $this->createStub(Driver::class);
        $driver->method('connect')->willReturnCallback(function () use (&$statements, &$connections): DriverConnection {
            ++$connections;
            $native = $this->createStub(DriverConnection::class);
            $native->method('getServerVersion')->willReturn('8.0.36');
            $native->method('exec')->willReturnCallback(static function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 0;
            });

            return $native;
        });
        $driver
            ->method('getDatabasePlatform')->willReturnCallback(
                static function (ServerVersionProvider $provider) use ($platform): AbstractPlatform {
                    $provider->getServerVersion();

                    return $platform;
                },
            );
        $connection = new ReaderConnection(['calendify_statement_timeout_ms' => $timeout], $driver);
        $connection->executeStatement('SELECT 1');
        $connection->executeStatement('SELECT 2');
        self::assertSame([$setting, 'SELECT 1', 'SELECT 2'], $statements);
        self::assertSame(1, $connections);
        $connection->close();
        $connection->executeStatement('SELECT 3');
        self::assertSame([$setting, 'SELECT 1', 'SELECT 2', $setting, 'SELECT 3'], $statements);
        self::assertSame(2, $connections);
        $connection->close();
    }

    public function testInvalidTimeoutCannotOpenAConnection(): void
    {
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::never())->method('connect');
        $connection = new ReaderConnection(['calendify_statement_timeout_ms' => -1], $driver);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('database.invalid_statement_timeout');
        $connection->executeStatement('SELECT 1');
    }

    public function testFailedInitializationClosesTheHandleAndRetriesOnlyWhenAnotherOperationConnects(): void
    {
        $attempt = 0;
        $statements = [];
        $driver = $this->createStub(Driver::class);
        $driver->method('getDatabasePlatform')->willReturn(new MySQL80Platform());
        $driver->method('connect')->willReturnCallback(function () use (&$attempt, &$statements): DriverConnection {
            $number = ++$attempt;
            $native = $this->createStub(DriverConnection::class);
            $native->method('exec')->willReturnCallback(static function (string $sql) use ($number, &$statements): int {
                $statements[] = $sql;
                if (1 === $number) {
                    throw new RuntimeException('synthetic.timeout_setup_failed');
                }

                return 0;
            });

            return $native;
        });
        $connection = new ReaderConnection([], $driver);
        try {
            $connection->executeStatement('SELECT 1');
            self::fail('Expected native initialization failure.');
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic.timeout_setup_failed', $failure->getMessage());
        }
        self::assertFalse($connection->isConnected());
        self::assertSame(1, $attempt);
        $connection->executeStatement('SELECT 2');
        self::assertSame(2, $attempt);
        self::assertSame(['SET SESSION max_execution_time = 5000', 'SET SESSION max_execution_time = 5000', 'SELECT 2'],
            $statements);
        $connection->close();
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\DependencyInjection\ConnectionFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PHPUnit\Framework\TestCase;

final class StatementTimeoutTest extends TestCase
{
    public function testNativeTimeoutIsInitializedOnceAndSurvivesOrdinaryQueriesUntilReconnect(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(false, $queries);
        try {
            self::assertSame(5000, $this->milliseconds($connection));
            $connection->executeQuery('SELECT 1')->fetchOne();
            $connection->executeQuery('SELECT 2')->fetchOne();
            self::assertCount(1, $this->timerSettings($queries));
            $connection->close();
            self::assertSame(5000, $this->milliseconds($connection));
            self::assertCount(2, $this->timerSettings($queries));
        } finally {
            $connection->close();
        }
    }

    /** Read the actual supported server's session value as verification metadata only. */
    private function milliseconds(Connection $connection): int
    {
        $maria = $connection->getDatabasePlatform() instanceof MariaDBPlatform;
        $value = $connection->fetchOne('SELECT @@SESSION.' . ($maria ? 'max_statement_time' : 'max_execution_time'));

        return (int) round((float) $value * ($maria ? 1000 : 1));
    }

    /** Select initialization statements without inspecting any parameter or domain row.
     * @return list<string>
     */
    private function timerSettings(QueryRecording $queries): array
    {
        return array_values(
            array_filter(
                $queries->statements,
                static fn(string $sql): bool => 1 === preg_match(
                    '/\ASET SESSION (?:max_statement_time|max_execution_time) = /',
                    $sql,
                ),
            ),
        );
    }

    public function testSymfonyFactoryConfigurationSetsTheNativeValueAndCanDisableItExplicitly(): void
    {
        foreach ([1234, 0] as $timeout) {
            $connection = ConnectionFactory::connect(
                'mysql://root@127.0.0.1:3306',
                statementTimeoutMilliseconds: $timeout,
            );
            try {
                self::assertSame($timeout, $this->milliseconds($connection));
            } finally {
                $connection->close();
            }
        }
    }

    public function testNativeScanCancellationRollsBackDomainWorkAndLeavesTheConnectionUsable(): void
    {
        $schema = SyntheticDatabase::recreate();
        $schema->close();
        $connection = ConnectionFactory::connect(
            'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            statementTimeoutMilliseconds: 10,
        );
        try {
            try {
                InjectedServices::make(TransactionManager::class, [$connection])->run(
                    function () use ($connection): void {
                        $connection->executeStatement(
                            "UPDATE core_installation SET storage_contract='invented-uncommitted' WHERE id=1",
                        );
                        $connection->fetchOne(
                            "WITH RECURSIVE synthetic_numbers(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM synthetic_numbers WHERE n<1000) SELECT SUM(CRC32(CONCAT(a.n,':',b.n))) FROM synthetic_numbers a CROSS JOIN synthetic_numbers b",
                        );
                    },
                );
                self::fail('The configured native statement timeout must interrupt this query.');
            } catch (OperationFailed $failure) {
                self::assertSame(FailureKind::Unavailable, $failure->kind());
                self::assertSame('operation.unavailable', $failure->publicCode());
                $driver = $failure->getPrevious();
                self::assertInstanceOf(DriverException::class, $driver);
                self::assertContains($driver->getCode(), [1969, 3024]);
            }
            self::assertFalse($connection->isTransactionActive());
            self::assertSame(
                'calendify-storage/1',
                $connection->fetchOne('SELECT storage_contract FROM core_installation WHERE id=1'),
            );
            self::assertSame(10, $this->milliseconds($connection));
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
    }
}

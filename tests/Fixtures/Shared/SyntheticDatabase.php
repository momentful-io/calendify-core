<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Shared\Persistence\Connection\ReaderConnection;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use LogicException;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;

/** Only the documented disposable schema and explicit SQL-test opt-in are accepted. */
final class SyntheticDatabase
{
    private static ?SyntheticRoleRules $roles = null;

    /** Compose another client of the same invented database with an explicit immutable read policy. */
    public static function withReadPolicy(Connection $connection, ReadPolicy $policy): Connection
    {
        $parameters = $connection->getParams();
        $parameters['calendify_read_policy'] = $policy;

        return DriverManager::getConnection($parameters, $connection->getConfiguration());
    }

    /** Compose a cache lifecycle client without changing SQL or another client's configuration. */
    public static function withClassificationCache(Connection $connection, ClassificationCacheMode $mode): Connection
    {
        $parameters = $connection->getParams();
        $parameters['calendify_classification_cache'] = $mode;

        return DriverManager::getConnection($parameters, $connection->getConfiguration());
    }

    public static function recreate(bool $install = true, ?LoggerInterface $operationLogger = null): Connection
    {
        $admin = self::connect(false, statementTimeoutMilliseconds: 30000);
        $admin->executeStatement('DROP DATABASE IF EXISTS ' . self::name());
        $admin->executeStatement(
            'CREATE DATABASE ' . self::name() . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        );
        $admin->close();
        self::$roles = new SyntheticRoleRules();
        if ($install) {
            // Fixture DDL uses its own handle; domain operations retain the production default.
            $connection = self::connect(statementTimeoutMilliseconds: 30000);
            InjectedServices::make(Installer::class, [$connection, new MockClock('2026-10-25T12:00:00+00:00')])
                ->install();
            $connection->close();
        }

        return self::connect(operationLogger: $operationLogger);
    }

    public static function connect(
        bool $database = true,
        ?LoggerInterface $queryGate = null,
        bool $buffered = true,
        ?RetentionPolicy $retention = null,
        int $statementTimeoutMilliseconds = 5000,
        ?LoggerInterface $operationLogger = null,
        ReadPolicy $readPolicy = new ReadPolicy(),
        ?ClassificationCacheMode $classificationCache = null,
    ): Connection {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            throw new LogicException('synthetic.explicit_sql_guard_required');
        }
        $parameters = [
            'calendify_statement_timeout_ms' => $statementTimeoutMilliseconds,
            'calendify_role_rules' => self::$roles ??= new SyntheticRoleRules(),
            'calendify_retention_policy' => $retention ?? new RetentionPolicy(),
            'driver' => 'pdo_mysql',
            'wrapperClass' => ReaderConnection::class,
            'host' => '127.0.0.1',
            'port' => 3306,
            'user' => 'root',
            'password' => '',
            'charset' => 'utf8mb4',
            'driverOptions' => [
                PDO::ATTR_EMULATE_PREPARES => false,
                Mysql::ATTR_MULTI_STATEMENTS => false,
                Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
            ],
        ];
        $parameters['calendify_read_policy'] = $readPolicy;
        // Explicit preparation is the fixture default. Set CALENDIFY_SYNTHETIC_CLASSIFICATION_CACHE
        // to exercise on-write or disabled cache maintenance with the same source data.
        $parameters['calendify_classification_cache'] = $classificationCache ?? ClassificationCacheMode::from(
            getenv('CALENDIFY_SYNTHETIC_CLASSIFICATION_CACHE') ?: 'rebuild_only',
        );
        if ($database) {
            $parameters['dbname'] = self::name();
        }
        if (null !== $operationLogger) {
            $parameters['calendify_operation_logger'] = $operationLogger;
        }
        $configuration = new Configuration();
        if (null !== $queryGate) {
            $configuration->setMiddlewares([new Middleware($queryGate)]);
        }
        $connection = DriverManager::getConnection($parameters, $configuration);
        $connection->executeStatement("SET time_zone='+00:00'");
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout=5');

        return $connection;
    }

    private static function name(): string
    {
        return 'calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
    }

    /** Exact supported migration identities, independent of the database's observed count.
     * @param list<string> $missing Explicitly removed acknowledgements in partial-upgrade fixtures
     */
    public static function assertMigrations(Connection $connection, array $missing = []): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL') || self::name() !== $connection->getDatabase()) {
            throw new LogicException('synthetic.exact_schema_required');
        }
        $files = glob(__DIR__ . '/../../../migrations/Version*.php') ?: [];
        $expected = array_map(
            static fn(string $file): string => 'Calendify\\Core\\Migrations\\' . basename(
                $file,
                '.php',
            ),
            $files,
        );
        Assert::assertNotEmpty($expected);
        Assert::assertSame([], array_values(array_diff($missing, $expected)));
        $expected = array_values(array_diff($expected, $missing));
        sort($expected, \SORT_STRING);
        Assert::assertSame(
            $expected,
            $connection->fetchFirstColumn('SELECT version FROM calendify_migration_versions ORDER BY version'),
        );
    }
}

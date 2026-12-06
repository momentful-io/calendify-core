<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Installation;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Migrations\Version202611160001;
use Calendify\Core\Shared\SchemaTables as Tables;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Psr\Log\NullLogger;

/**
 * @internal
 */
final readonly class SchemaMigrations
{
    private const EXPECTED = [Version202611160001::class];

    public function __construct(private Connection $connection, private Persistence\SchemaHistory $schemaHistory) {}

    /** Explicit operator installation/upgrade operation, never automatic request-time DDL. */
    public function migrate(): void
    {
        $factory = DependencyFactory::fromConnection(new ConfigurationArray([
            'migrations_paths' => [
                'Calendify\\Core\\Migrations' => \dirname(__DIR__, 3) . '/migrations',
            ],
            'table_storage' => ['table_name' => Tables::CALENDIFY_MIGRATION_VERSIONS],
            'all_or_nothing' => false,
        ]), new ExistingConnection($this->connection), new NullLogger());
        $factory->getMetadataStorage()->ensureInitialized();
        if ([] !== array_diff($this->versions(), self::EXPECTED)) {
            throw new OperationFailed(
                'installation.unsupported_schema',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
        $latest = $factory->getVersionAliasResolver()->resolveVersionAlias('latest');
        $factory
            ->getMigrator()->migrate(
                $factory
                    ->getMigrationPlanCalculator()->getPlanUntilVersion($latest),
                new MigratorConfiguration(),
            );
        $this->assertCurrent();
    }

    /** @return list<string> */
    private function versions(): array
    {
        return $this->schemaHistory->versions();
    }

    public function assertCurrent(): void
    {
        if (self::EXPECTED !== $this->versions()) {
            throw new OperationFailed(
                'installation.unsupported_or_incomplete_schema',
                failureKind: FailureKind::Unavailable,
                failureCode: 'installation.unavailable',
            );
        }
    }
}

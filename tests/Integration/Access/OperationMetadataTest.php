<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Access;

use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Operations\Persistence\TimeUpgradeQueries;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OperationMetadataTest extends TestCase
{
    private PublicationScenario $s;

    public function testRepeatedGuardsShareOnlyLockedInstallationMetadataWithinOneOperation(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            InjectedServices::make(TransactionManager::class, [$connection])->run(function () use ($connection): void {
                $guard = InjectedServices::make(InstallationGuard::class, [$connection]);
                $guard->check();
                $guard->check();
                $guard->checkTemporal();
                $grants = InjectedServices::make(RoleGrants::class, [$connection]);
                $account = $this->s->accounts->internal($this->s->owner);
                self::assertTrue($grants->allows($account, 'publisher.create'));
                $connection->executeStatement(
                    "DELETE a FROM role_assignment a JOIN role r ON r.id=a.role_id WHERE a.account_id=? AND r.role_key='calendify.provider'",
                    [$account],
                );
                self::assertFalse(
                    $grants->allows($account, 'publisher.create'),
                    'Current assignments are never memoized with schema facts.',
                );
            });
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT version FROM calendify_migration_versions',
                    ),
                ),
            );
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT normalization_policy'),
                ),
            );
            $this->s->connection->executeStatement('UPDATE core_installation SET maintenance=1 WHERE id=1');
            try {
                InjectedServices::make(TransactionManager::class, [$connection])->run(
                    fn() => InjectedServices::make(InstallationGuard::class, [$connection])->check(),
                );
                self::fail('A later operation must see current maintenance state');
            } catch (DomainException $e) {
                self::assertSame('installation.incompatible_or_maintenance', $e->getMessage());
            }
        } finally {
            $connection->close();
        }
    }

    public function testRollbackDiscardsMetadataAndExplicitMaintenanceWriteInvalidatesItsLockedRow(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $transactions = InjectedServices::make(TransactionManager::class, [$connection]);
            try {
                $transactions->run(function () use ($connection): void {
                    InjectedServices::make(InstallationGuard::class, [$connection])->check();
                    throw new RuntimeException('synthetic.rollback');
                });
            } catch (RuntimeException $e) {
                self::assertSame('synthetic.rollback', $e->getMessage());
            }
            $transactions->run(function () use ($connection): void {
                InjectedServices::make(InstallationGuard::class, [$connection])->check();
                InjectedServices::make(TimeUpgradeQueries::class, [$connection])->advance(['maintenance' => true]);
                try {
                    InjectedServices::make(InstallationGuard::class, [$connection])->check();
                    self::fail('Own maintenance transition must invalidate cached installation row');
                } catch (DomainException $e) {
                    self::assertSame('installation.incompatible_or_maintenance', $e->getMessage());
                }
            });
            self::assertCount(
                2,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_starts_with(
                        $sql,
                        'SELECT version FROM calendify_migration_versions',
                    ),
                ),
            );
            self::assertCount(
                3,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_starts_with($sql, 'SELECT normalization_policy'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testForeignKeyFactsAreReusedOnlyWithinTheOperationAndUnknownFutureReferencesStillRefuse(): void
    {
        $queries = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $transactions = InjectedServices::make(TransactionManager::class, [$connection]);
            $transactions->run(function () use ($connection): void {
                $references = InjectedServices::make(DeletionReferenceQueries::class, [$connection]);
                self::assertTrue($references->publications());
                self::assertTrue($references->publications());
            });
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'information_schema.KEY_COLUMN_USAGE'),
                ),
            );
            $this->s->connection->executeStatement(
                'CREATE TABLE synthetic_unlisted_reference(id BIGINT UNSIGNED PRIMARY KEY,publication_id BIGINT UNSIGNED NOT NULL,FOREIGN KEY(publication_id) REFERENCES publication(id) ON DELETE CASCADE) ENGINE=InnoDB',
            );
            $transactions->run(
                fn() => self::assertFalse(
                    InjectedServices::make(DeletionReferenceQueries::class, [$connection])->publications(),
                ),
            );
            self::assertCount(
                2,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains($sql, 'information_schema.KEY_COLUMN_USAGE'),
                ),
            );
        } finally {
            $connection->close();
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
    }
}

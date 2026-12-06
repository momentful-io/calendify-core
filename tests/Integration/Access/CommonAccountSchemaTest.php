<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Access;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** Current-model installation and shared identity constraints, using only fresh synthetic state. */
final class CommonAccountSchemaTest extends TestCase
{
    public function testFreshInstallHasOneAccountIdentityAndNoParallelPublisherOrAddressTable(): void
    {
        $connection = SyntheticDatabase::recreate();
        try {
            $tables = $connection->createSchemaManager()->listTableNames();
            self::assertCount(49, $tables);
            self::assertContains('cache_collection_order', $tables);
            self::assertContains('publication_search_document', $tables);
            self::assertContains('publication_search_title', $tables);
            self::assertNotContains('search_index_epoch', $tables);
            self::assertNotContains('publisher', $tables);
            self::assertNotContains('profile_address', $tables);
            SyntheticDatabase::assertMigrations($connection);
            $namespace = InjectedServices::make(Installer::class, [$connection, new MockClock('2026-11-16T12:00:00Z')])
                ->install();
            self::assertSame(
                $namespace->bytes(),
                $connection->fetchOne('SELECT namespace_uuid FROM core_installation'),
            );
            self::assertSame(
                0,
                (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='publisher'",
                ),
            );
            self::assertSame(
                9,
                (int) $connection->fetchOne(
                    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='publisher_id' AND REFERENCED_TABLE_NAME='account'",
                ),
            );
        } finally {
            $connection->close();
        }
    }

    public function testManagedIdentityCannotBecomeAnAuthenticatedHuman(): void
    {
        $connection = SyntheticDatabase::recreate();
        try {
            $id = Identity::create();
            $connection->insert('account', [
                'public_uuid' => $id->bytes(),
                'kind' => 'managed',
                'state' => 'active',
                'display_name' => 'Synthetic festival',
                'profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{}}',
                'preferences' => '{"schema":"urn:calendify:payload:account-preferences:1","data":{}}',
                'created_at' => '2026-11-16 12:00:00',
            ], ['public_uuid' => ParameterType::BINARY]);
            $internal = $connection->lastInsertId();
            $connection->beginTransaction();
            try {
                InjectedServices::make(CurrentAccount::class, [$connection])->read(new AuthenticatedAccount($id, '1'));
                self::fail('A non-login managed account must never authenticate.');
            } catch (AuthenticationDenied $failure) {
                self::assertSame('authentication.no_longer_valid', $failure->getMessage());
            } finally {
                $connection->rollBack();
            }
            try {
                $connection->update(
                    'account',
                    ['username' => 'forged', 'username_key' => 'forged', 'activated_at' => '2026-11-16 12:00:00'],
                    ['id' => $internal],
                );
                self::fail('Managed identities cannot acquire login state.');
            } catch (DriverException) {
                self::assertNull($connection->fetchOne('SELECT username FROM account WHERE id=?', [$internal]));
            }
        } finally {
            $connection->close();
        }
    }

    public function testUnknownDevelopmentHistoryIsRefusedInsteadOfConverted(): void
    {
        $connection = SyntheticDatabase::recreate();
        try {
            $connection->insert(
                'calendify_migration_versions',
                ['version' => 'Calendify\\Core\\Migrations\\Version202611150050'],
            );
            $this->expectExceptionMessage('installation.unsupported_schema');
            InjectedServices::make(SchemaMigrations::class, [$connection])->migrate();
        } finally {
            $connection->close();
        }
    }
}

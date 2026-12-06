<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Operations;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\ProviderProofQueries;
use Calendify\Core\Module\Operations\Console\DataRetentionCommand;
use Calendify\Core\Shared\DependencyInjection\ConnectionFactory;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class DataRetentionTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $logDirectory;
    private JsonFileLogger $logs;
    /** @var list<Connection> */
    private array $loggingConnections = [];

    public function testExpiredOwnershipOfferCleanupKeepsOwnersRolesAndFutureOffersThroughLibraryAndCommand(): void
    {
        $s = $this->scenario;
        $connection = $s->connection;
        $factory = new CoreFactory($connection, $s->accounts->clock);
        $ownership = $factory->ownership();
        $retention = $factory->dataRetention();
        $login = fn(string $name) => $s->accounts->login->password(
            $name,
            TestAccounts::PASSWORD,
            $s->accounts->address,
        );
        $s->accounts->active('OfferCleanupBob', 'offer-bob@example.invalid');
        $role = new OwnershipRole(
            $s->role('calendify.publisher_owner'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
        );
        $offers = [];
        $acceptedTarget = null;
        foreach (['accepted', 'rejected', 'withdrawn', 'pending'] as $state) {
            $publisher = $factory->resources()->accounts->createManaged(
                $login('Owner'),
                'Invented ' . $state . ' offer',
            );
            $owner = $login('Owner');
            $bob = $login('OfferCleanupBob');
            $target = new OwnershipTarget('publisher', $publisher->id);
            $current = $ownership->state($owner, $target);
            $offer = $ownership->propose(
                $owner,
                $target,
                $current->version,
                $current->resourceVersion,
                $bob->id,
                role: $role,
            );
            if ('accepted' === $state) {
                $offer = $ownership->accept($bob, $offer->id, $offer->version);
                $acceptedTarget = $target;
            } elseif ('pending' !== $state) {
                $offer = $ownership->close('withdrawn' === $state ? $owner : $bob, $offer->id, $offer->version, $state);
            }
            $offers[$state] = $offer;
        }
        self::assertEquals(
            $offers['accepted'],
            $ownership->accept($login('OfferCleanupBob'), $offers['accepted']->id, '1'),
        );
        self::assertSame(['deleted' => 0, 'complete' => true], $retention->purgeOwnershipOffers($s->admin));
        $s->accounts->clock->sleep(6 * 86400);
        $owner = $login('Owner');
        $bob = $login('OfferCleanupBob');
        $target = new OwnershipTarget('publisher', $s->publisher);
        $current = $ownership->state($owner, $target);
        $future = $ownership->propose(
            $owner,
            $target,
            $current->version,
            $current->resourceVersion,
            $bob->id,
            role: $role,
        );
        $s->accounts->clock->sleep(86400);
        $snapshot = static function () use ($connection): array {
            $rows = [];
            foreach (
                [
                    'ownership_scope' => 'id',
                    'ownership_member' => 'scope_id,account_id',
                    'role_assignment' => 'id',
                    'ownership_offer' => 'id',
                ] as $table => $order
            ) {
                $rows[] = $connection->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY ' . $order);
            }

            return $rows;
        };
        $before = $snapshot();
        // Re-running the current installer preserves retained consent and ownership records.
        $factory->installation()->install();
        SyntheticDatabase::assertMigrations($connection);
        self::assertSame($before, $snapshot());
        $index = $connection->createSchemaManager()->listTableIndexes('ownership_offer')['ix_owner_offer_expiry'];
        self::assertSame(['expires_at', 'id'], $index->getColumns());
        self::assertFalse($index->isUnique());
        $command = new CommandTester(new DataRetentionCommand($factory->installation(), $retention, new NullLogger()));
        foreach ([1, 2] as $limit) {
            self::assertSame(
                1,
                $command->execute(
                    [
                        'operation' => 'purge-ownership-offers',
                        '--administrator' => (string) $s->admin->id,
                        '--limit' => (string) $limit,
                    ],
                ),
            );
            self::assertSame(['deleted' => $limit, 'complete' => false],
                json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        }
        self::assertSame(['deleted' => 1, 'complete' => true], $retention->purgeOwnershipOffers($s->admin));
        self::assertSame(array_slice($before, 0, 3), array_slice($snapshot(), 0, 3));
        $bob = $login('OfferCleanupBob');
        self::assertSame([(string) $future->id],
            array_map(static fn($offer): string => (string) $offer->id, $ownership->offers($bob)->items));
        self::assertContains(
            (string) $bob->id,
            array_map(static fn(Identity $id): string => (string) $id, $ownership->state($bob, $acceptedTarget)->owners),
        );
        foreach (
            [
                fn() => $ownership->offer($bob, $offers['accepted']->id),
                fn() => $ownership->accept($bob, $offers['accepted']->id, '1'),
            ] as $removed
        ) {
            try {
                $removed();
                self::fail('A purged offer remained available for lookup or replay.');
            } catch (DomainException $failure) {
                self::assertSame('resource.not_found', $failure->getMessage());
            }
        }
    }

    public function testOwnershipOfferCleanupRequiresCurrentAuthorityAndProtectsUnknownReferencesAndRollback(): void
    {
        $s = $this->scenario;
        $connection = $s->connection;
        $factory = new CoreFactory($connection, $s->accounts->clock);
        $ownership = $factory->ownership();
        $retention = $factory->dataRetention();
        $bob = $s->accounts->active('OfferGuardBob', 'offer-guard@example.invalid');
        $target = new OwnershipTarget('publisher', $s->publisher);
        $current = $ownership->state($s->owner, $target);
        $offer = $ownership->propose($s->owner, $target, $current->version, $current->resourceVersion, $bob->id);
        $s->accounts->clock->sleep(7 * 86400);
        try {
            $retention->purgeOwnershipOffers($s->owner);
            self::fail('An ordinary owner performed global operator cleanup.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('roles.manage', $failure->action);
        }
        foreach ([0, 10001] as $limit) {
            try {
                $retention->purgeOwnershipOffers($s->admin, $limit);
                self::fail('An invalid cleanup bound was accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('retention.invalid_limit', $failure->getMessage());
            }
        }
        $connection->executeStatement(
            'CREATE TABLE invented_offer_reference (id BIGINT UNSIGNED PRIMARY KEY,offer_id BIGINT UNSIGNED NOT NULL,CONSTRAINT fk_invented_offer_reference FOREIGN KEY(offer_id) REFERENCES ownership_offer(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        try {
            $internal = $connection->fetchOne(
                'SELECT id FROM ownership_offer WHERE public_uuid=?',
                [$offer->id->bytes()],
                [ParameterType::BINARY],
            );
            $connection->insert('invented_offer_reference', ['id' => 1, 'offer_id' => $internal]);
            try {
                $retention->purgeOwnershipOffers($s->admin);
                self::fail('Cleanup cascaded into an unknown extension dependent.');
            } catch (DomainException $failure) {
                self::assertSame('retention.ownership_offer_references_require_resolution', $failure->getMessage());
            }
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM invented_offer_reference'));
            self::assertSame(1, $this->ownershipOfferCount());
        } finally {
            $connection->executeStatement('DROP TABLE invented_offer_reference');
        }
        $connection->executeStatement(
            "CREATE TRIGGER invented_offer_purge_failure BEFORE DELETE ON ownership_offer FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented offer purge failure'",
        );
        try {
            try {
                $retention->purgeOwnershipOffers($s->admin);
                self::fail('Cleanup committed despite a domain SQL failure.');
            } catch (Exception) {
                self::assertSame(1, $this->ownershipOfferCount());
            }
        } finally {
            $connection->executeStatement('DROP TRIGGER invented_offer_purge_failure');
        }
        self::assertSame(['deleted' => 1, 'complete' => true], $retention->purgeOwnershipOffers($s->admin));
    }

    /** SQL observes mutable external state, including work rolled back behind this connection.
     * @phpstan-impure
     */
    private function ownershipOfferCount(): int
    {
        return (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM ownership_offer');
    }

    public function testNativeConnectionConfigurationControlsFileLogRetention(): void
    {
        $this->logs = new JsonFileLogger($this->logDirectory, 7);
        $connection = ConnectionFactory::connect(
            'mysql://root@127.0.0.1:3306/calendify_test_' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION,
            statementTimeoutMilliseconds: 5000,
        );
        FixturePolicies::configure(
            $connection,
            ['retentionPolicy' => new RetentionPolicy(7, 0), 'operationLogger' => $this->logs],
        );
        $this->loggingConnections[] = $connection;
        $factory = new CoreFactory($connection, $this->scenario->accounts->clock);
        self::assertSame(7, $factory->dataRetention()->policy()->auditDays);
        self::assertSame(0, $factory->dataRetention()->policy()->backupDays);
        $before = $factory->resources()->accounts->settings($this->scenario->owner);
        $factory->resources()->accounts->update(
            $this->scenario->owner,
            $this->scenario->owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Invented configured retention')->withProfileVisibility('private')
                ->withPreferences($before->preferences)->withoutBiography()->withoutWebsite(),
        );
        $now = $this->scenario->accounts->clock->now();
        self::assertCount(1, $this->logs->read($now, action: 'account.update')['items']);
        self::assertCount(1, $this->logs->read($now->modify('+6 days'), action: 'account.update')['items']);
        self::assertSame([], $this->logs->read($now->modify('+7 days'), action: 'account.update')['items']);
    }

    public function testZeroDoesNotPersistNewSuccessOrDenialPayloads(): void
    {
        $connection = $this->loggedConnection(new RetentionPolicy(0, 0));
        $factory = new CoreFactory($connection, $this->scenario->accounts->clock);
        $before = $factory->resources()->accounts->settings($this->scenario->owner);
        $saved = $factory->resources()->accounts->update(
            $this->scenario->owner,
            $this->scenario->owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Immediate')->withProfileVisibility('private')->withPreferences(
                $before->preferences,
            )->withoutBiography()->withoutWebsite(),
        );
        self::assertNotSame($before->version, $saved->version);
        try {
            $factory->accountAdministration()->accounts($this->scenario->owner);
            self::fail('Zero audit retention bypassed authority.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('roles.manage', $failure->action);
        }
        self::assertSame([], glob($this->logDirectory . '/*.jsonl'));
    }

    /** Connects an independent synthetic domain handle with the test's file logger. */
    private function loggedConnection(?RetentionPolicy $retention = null): Connection
    {
        $parameters = $this->scenario->connection->getParams();
        $parameters['calendify_operation_logger'] = $this->logs;
        $parameters['calendify_retention_policy'] = $retention ?? new RetentionPolicy();
        $connection = DriverManager::getConnection($parameters);
        $this->loggingConnections[] = $connection;

        return $connection;
    }

    public function testShorterFilePolicyPrunesExpiredDaysAndLongerPolicyCannotRecoverRemovedRecords(): void
    {
        $connection = $this->loggedConnection(new RetentionPolicy(7, 30));
        $now = $this->scenario->accounts->clock->now();
        InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')->record(
            'example.old',
            'success',
            $now->modify('-8 days'),
        );
        InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')->record(
            'example.recent',
            'success',
            $now->modify('-6 days'),
        );
        $short = new JsonFileLogger($this->logDirectory, 7);
        $operation = (new CoreFactory($connection, $this->scenario->accounts->clock))->diagnostics($short);
        self::assertSame(['example.recent'], array_column($short->read($now)['items'], 'event'));
        self::assertCount(2, glob($this->logDirectory . '/*.jsonl') ?: []);
        self::assertSame(1, $operation->pruneLogs($this->scenario->admin));
        $long = new JsonFileLogger($this->logDirectory, 90);
        self::assertSame(['example.recent'], array_column($long->read($now)['items'], 'event'));
        self::assertSame(0, $long->prune($now));
    }

    public function testZeroFileRetentionPrunesExistingFilesIncludingFutureDatedFiles(): void
    {
        $connection = $this->loggedConnection(new RetentionPolicy(0, 0));
        $now = $this->scenario->accounts->clock->now();
        foreach ([-1, 0, 1] as $offset) {
            $this->logs->info('example.zero', [
                'id' => (string) Identity::create(),
                'result' => 'success',
                'occurredAt' => $now->modify($offset . ' days')->format('Y-m-d\TH:i:s.u\Z'),
            ]);
        }
        $zero = new JsonFileLogger($this->logDirectory, 0);
        $operation = (new CoreFactory($connection, $this->scenario->accounts->clock))->diagnostics($zero);
        self::assertSame([], $operation->logs($this->scenario->admin)['items']);
        self::assertCount(3, glob($this->logDirectory . '/*.jsonl') ?: []);
        self::assertSame(3, $operation->pruneLogs($this->scenario->admin));
        self::assertSame([], glob($this->logDirectory . '/*.jsonl'));
        self::assertSame(0, $operation->pruneLogs($this->scenario->admin));
    }

    public function testExpiredProviderProofPurgeIsBoundedAuditedAndDoesNotRemoveOtherActions(): void
    {
        $connection = $this->loggedConnection();
        $queries = new ProviderProofQueries($connection);
        $unchanged = $connection->fetchAllAssociative(
            "SELECT * FROM account_action WHERE kind<>'social-proof' ORDER BY id",
        );
        foreach ([-60, -1, 300] as $seconds) {
            $queries->insert(
                $this->scenario->accounts->internal($this->scenario->owner),
                $this->scenario->owner->securityVersion,
                ProviderReauthenticationToken::issue(),
                $this->scenario->accounts->clock->now()->modify($seconds . ' seconds')->format('Y-m-d H:i:s.u'),
                '{}',
            );
        }
        $api = (new CoreFactory($connection, $this->scenario->accounts->clock))->dataRetention();
        try {
            $api->purgeProviderProofs($this->scenario->owner);
            self::fail('A normal owner cannot run operator cleanup.');
        } catch (AuthorizationDenied) {
            self::assertSame(
                3,
                (int) $connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
            );
        }
        self::assertSame(['deleted' => 1, 'complete' => false], $api->purgeProviderProofs($this->scenario->admin, 1));
        self::assertSame(['deleted' => 1, 'complete' => true], $api->purgeProviderProofs($this->scenario->admin, 1));
        self::assertSame(
            1,
            (int) $connection->fetchOne("SELECT COUNT(*) FROM account_action WHERE kind='social-proof'"),
        );
        self::assertSame(
            $unchanged,
            $connection->fetchAllAssociative("SELECT * FROM account_action WHERE kind<>'social-proof' ORDER BY id"),
        );
        self::assertCount(
            2,
            $this->logs->read(
                $this->scenario->accounts->clock->now(),
                action: 'retention.provider_proofs_purge',
                result: 'success',
            )['items'],
        );
    }

    public function testCleanupRequiresCurrentOperatorPermission(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->expectException(AuthorizationDenied::class);
        $factory->diagnostics($this->logs)->pruneLogs($this->scenario->owner);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->logDirectory = sys_get_temp_dir() . '/calendify-retention-' . bin2hex(random_bytes(8));
        $this->logs = new JsonFileLogger($this->logDirectory);
    }

    protected function tearDown(): void
    {
        foreach ($this->loggingConnections as $connection) {
            $connection->close();
        }
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($this->logDirectory)) {
                rmdir($this->logDirectory);
            }
        }
    }
}

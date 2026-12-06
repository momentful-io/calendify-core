<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Privacy\ErasureRecoveryCleanup;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

/** Real current operations and invented older SQL states; no private backup is accessed. */
final class ErasurePublisherDeletionTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;
    private OwnershipTarget $target;

    public function testExplicitEmptyPublisherDeletionRemovesItsGrantsAndInvalidatesSurvivingEditors(): void
    {
        $scenario = $this->scenario;
        $accounts = $this->core->resources()->accounts;
        $addresses = $this->core->profileAddresses();
        $accounts->update(
            $scenario->owner,
            $scenario->owner->id,
            $this->core->resources()->accounts->settings($scenario->owner)->version,
            AccountPatch::empty()->withPublicSlug('erased-person'),
        );
        $accounts->update(
            $scenario->owner,
            $scenario->publisher,
            '1',
            AccountPatch::empty()->withPublicSlug('erased-publisher'),
        );
        $editor = $scenario->accounts->active('Editor', 'editor@example.invalid');
        $this->core
            ->roleAssignments()->assign(
                $scenario->admin,
                $editor->id,
                $scenario->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor($scenario->connection, $scenario->role('calendify.publisher_owner')),
                RoleScope::publisher($scenario->publisher),
            );
        $editor = $scenario->accounts->login->password('Editor', TestAccounts::PASSWORD, $scenario->accounts->address);
        $api = $this->api();
        $receipt = $api->confirm($scenario->owner, TestAccounts::PASSWORD, $scenario->accounts->address);
        self::assertFalse($this->publisherExists());
        self::assertFalse($this->accountExists());
        self::assertEqualsCanonicalizing([$scenario->admin->id->bytes(), $editor->id->bytes()],
            $scenario->connection->fetchFirstColumn(
                'SELECT a.public_uuid FROM ownership_scope s JOIN account a ON a.id=s.publisher_id',
            ));
        self::assertSame(0, (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM ownership_grant'));
        self::assertSame(
            0,
            (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM role_assignment WHERE publisher_id IS NOT NULL'),
        );
        $this->failure(fn() => $this->core->resources()->accounts->current($editor), 'authentication.no_longer_valid');
        self::assertEquals(
            $editor->id,
            $scenario->accounts->login->password('Editor', TestAccounts::PASSWORD, $scenario->accounts->address)->id,
        );
        self::assertSame($scenario->admin->id, $this->core->resources()->accounts->current($scenario->admin)->id);
        self::assertTrue($receipt->logRecorded);
        self::assertArrayHasKey((string) $scenario->owner->id, $this->log->accounts($scenario->accounts->clock->now()));
        self::assertFalse($receipt->cleanupPending);
        self::assertSame(
            0,
            (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM account WHERE public_slug IS NOT NULL'),
        );
        self::assertNull($addresses->resolve(null, 'erased-person'));
        self::assertNull($addresses->resolve(null, 'erased-publisher'));
    }

    /** @param list<AccountStateCleanup> $cleanup */
    private function api(array $cleanup = []): AccountErasure
    {
        return (new SecurityFactory(
            $this->scenario->connection, $this->scenario->accounts->clock, $this->scenario->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))->accountErasure($this->scenario->accounts->hasher, $this->log, $cleanup);
    }

    private function publisherExists(): bool
    {
        return false !== $this->scenario->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->target->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function accountExists(): bool
    {
        return false !== $this->scenario->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->scenario->owner->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function failure(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected ' . $code);
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testSingleConfirmationIncludesAChildCreatedBeforeConfirmation(): void
    {
        $event = $this->scenario->event();
        $api = $this->api();
        $receipt = $api->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($this->publisherExists());
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertTrue($receipt->logRecorded);
        self::assertFalse($receipt->cleanupPending);
    }

    public function testSingleConfirmationPreservesAGenuinelySharedPublisherAndItsRemainingOwner(): void
    {
        $accounts = $this->core->resources()->accounts;
        $addresses = $this->core->profileAddresses();
        $accounts->update(
            $this->scenario->owner,
            $this->scenario->owner->id,
            $this->core->resources()->accounts->settings($this->scenario->owner)->version,
            AccountPatch::empty()->withPublicSlug('erased-person'),
        );
        $accounts->update(
            $this->scenario->owner,
            $this->scenario->publisher,
            '1',
            AccountPatch::empty()->withPublicSlug('shared-publisher'),
        );
        $other = $this->scenario->accounts->active('Coowner', 'coowner@example.invalid');
        $ownership = $this->core->ownership();
        $state = $ownership->state($this->scenario->owner, $this->target);
        $offer = $ownership->propose(
            $this->scenario->owner,
            $this->target,
            $state->version,
            $state->resourceVersion,
            $other->id,
            role: new OwnershipRole(
                $this->scenario->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor(
                    $this->scenario->connection,
                    $this->scenario->role('calendify.publisher_owner'),
                ),
            ),
        );
        $ownership->accept($other, $offer->id, $offer->version);
        $api = $this->api();
        $receipt = $api->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($this->publisherExists());
        self::assertFalse($this->accountExists());
        $other = $this->scenario->accounts->login->password(
            'Coowner',
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
        self::assertEquals([$other->id], $ownership->state($other, $this->target)->owners);
        self::assertNull($addresses->resolve($other, 'erased-person'));
        self::assertSame('shared-publisher', $addresses->resolve($other, 'shared-publisher')?->slug);
        $profile = $accounts->profile($other, $this->scenario->publisher);
        self::assertNotNull($profile);
        self::assertSame('managed', $profile->kind);
        self::assertEquals($this->scenario->publisher, $profile->id);
        self::assertNotEquals($this->scenario->owner->id, $profile->id);
        self::assertArrayNotHasKey('profilePublisher', get_object_vars($accounts->settings($other)));
    }

    public function testSharedCalendarRequiresAcceptedPublisherTransferBeforeAccountErasure(): void
    {
        $s = $this->scenario;
        $calendar = $s->calendar(visibility: 'private');
        $bob = $s->accounts->active('Bob', 'bob@example.invalid');
        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publication', $calendar->id);
        $state = $ownership->state($s->owner, $target);
        $role = new OwnershipRole(
            $s->role('calendify.publisher_owner'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
        );
        $shared = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $role,
        );
        $ownership->accept($bob, $shared->id, $shared->version);
        $alice = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $this->failure(fn() => $this
            ->api()->confirm($alice, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        $this->assertUnchanged();
        $state = $ownership->state($alice, $this->target);
        $transfer = $ownership->propose(
            $alice,
            $this->target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
            $role,
        );
        $this->failure(fn() => $this
            ->api()->confirm($alice, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        $this->assertUnchanged();
        $bob = $s->accounts->login->password('Bob', TestAccounts::PASSWORD, $s->accounts->address);
        $ownership->accept($bob, $transfer->id, $transfer->version);
        $alice = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $bob = $s->accounts->login->password('Bob', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertEquals([$bob->id], $ownership->state($bob, $this->target)->owners);
        $version = $s->version($calendar->id);
        $receipt = $this->api()->confirm($alice, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertFalse($this->accountExists());
        self::assertTrue($this->publisherExists());
        self::assertSame($version, $s->version($calendar->id));
        $retained = $this->core->resources()->find($bob, $calendar->id);
        self::assertNotNull($retained);
        self::assertSame(
            $s->publisher->bytes(),
            $s->connection->fetchOne(
                'SELECT p.public_uuid FROM publication c JOIN account p ON p.id=c.publisher_id WHERE c.public_uuid=?',
                [$calendar->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertEquals([$bob->id], $ownership->state($bob, $target)->owners);
        self::assertArrayHasKey((string) $s->owner->id, $this->log->accounts($s->accounts->clock->now()));
    }

    private function assertUnchanged(): void
    {
        self::assertTrue($this->publisherExists());
        self::assertTrue($this->accountExists());
        self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    public function testAnUnknownCascadingExtensionReferenceRefusesBeforeAnyIntentOrDataLoss(): void
    {
        $connection = $this->scenario->connection;
        $connection->executeStatement(
            'CREATE TABLE synthetic_publisher_reference (id BIGINT UNSIGNED PRIMARY KEY,publisher_id BIGINT UNSIGNED NOT NULL,FOREIGN KEY(publisher_id) REFERENCES account(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        try {
            $connection->executeStatement(
                "INSERT INTO synthetic_publisher_reference SELECT 1,id FROM account WHERE kind='managed'",
            );
            $this->failure(fn() => $this
                ->api()->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address),
                'erasure.resource_reconciliation_required');
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM synthetic_publisher_reference'));
            $this->assertUnchanged();
        } finally {
            $connection->executeStatement('DROP TABLE synthetic_publisher_reference');
        }
    }

    public function testEmptyPublisherSnapshotFencesANewForeignKeyChildUntilCommit(): void
    {
        $other = SyntheticDatabase::connect();
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $child = [
            'public_uuid' => Identity::create()->bytes(),
            'publisher_id' => (string) $other->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->target->id->bytes()],
                [ParameterType::BINARY],
            ),
            'label' => 'Invented concurrent place',
            'address' => '{"schema":"urn:calendify:payload:location-address:1","data":{}}',
        ];
        $entered = false;
        $blocked = false;
        $gate = new InstallationQueryGate(static function () use ($other, $child, &$entered, &$blocked): void {
            $entered = true;
            try {
                $other->insert('location', $child, ['public_uuid' => ParameterType::BINARY]);
                self::fail('A new publisher child crossed the empty-resource snapshot.');
            } catch (RetryableException) {
                $blocked = true;
            }
        }, 'FROM information_schema.KEY_COLUMN_USAGE', contains: true);
        $reading = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $api = (new SecurityFactory(
                $reading,
                $this->scenario->accounts->clock,
                $this->scenario->accounts->securityDirectory,
                str_repeat('synthetic-only-key', 3),
            ))->accountErasure($this->scenario->accounts->hasher, $this->log);
            $receipt = $api->confirm(
                $this->scenario->owner,
                TestAccounts::PASSWORD,
                $this->scenario->accounts->address,
            );
            self::assertTrue($entered, 'The current empty-publisher scheduling boundary was not reached.');
            self::assertTrue($blocked);
            self::assertFalse($this->publisherExists());
            self::assertSame(0, (int) $other->fetchOne('SELECT COUNT(*) FROM location'));
            self::assertFalse($receipt->cleanupPending);
        } finally {
            $reading->close();
            $other->close();
        }
    }

    public function testPublisherDeleteFailureRollsBackAccountGrantsAndContentsWithoutASuccessLog(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $s->connection->executeStatement(
            "CREATE TRIGGER synthetic_publisher_delete_failure BEFORE DELETE ON account FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.publisher_delete_failure'",
        );
        try {
            $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
            self::fail('Late publisher deletion failure must roll back the entire erasure.');
        } catch (Exception $failure) {
            self::assertStringContainsString('synthetic.publisher_delete_failure', $failure->getMessage());
            $this->assertUnchanged();
            self::assertNotNull($this->core->resources()->find($s->owner, $event->id));
        } finally {
            $s->connection->executeStatement('DROP TRIGGER synthetic_publisher_delete_failure');
        }
        $result = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse($this->publisherExists());
        self::assertFalse($this->accountExists());
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
    }

    public function testExplicitRestoredAccountErasureReportsPendingCleanupWithoutBlockingOtherAccounts(): void
    {
        $connection = $this->scenario->connection;
        $owner = $this->scenario->accounts->internal($this->scenario->owner);
        $publisher = (string) $connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->target->id->bytes()],
            [ParameterType::BINARY],
        );
        $snapshot = [
            'account' => $connection->fetchAllAssociative(
                'SELECT * FROM account WHERE id IN (?,?) ORDER BY id',
                [$owner, $publisher],
            ),
            'role_assignment' => $connection->fetchAllAssociative(
                'SELECT * FROM role_assignment WHERE account_id=?',
                [$owner],
            ),
            'ownership_scope' => $connection->fetchAllAssociative(
                'SELECT * FROM ownership_scope WHERE publisher_id IN (?,?)',
                [$owner, $publisher],
            ),
            'ownership_member' => $connection->fetchAllAssociative(
                'SELECT * FROM ownership_member WHERE account_id=?',
                [$owner],
            ),
            'ownership_grant' => $connection->fetchAllAssociative(
                'SELECT * FROM ownership_grant WHERE account_id=?',
                [$owner],
            ),
        ];
        $cleanup = new ErasureRecoveryCleanup();
        $api = $this->api([$cleanup]);
        $api->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($this->publisherExists());
        self::assertSame(1, $cleanup->calls);
        foreach ($snapshot as $table => $rows) {
            foreach ($rows as $row) {
                $binary = array_intersect_key(
                    [
                        'public_uuid' => ParameterType::BINARY,
                        'username_key' => ParameterType::BINARY,
                        'email_key' => ParameterType::BINARY,
                    ],
                    $row,
                );
                $connection->insert($table, $row, $binary);
            }
        }
        $cleanup->hasPrivateState = true;
        $cleanup->canFinish = false;
        $result = $api->eraseRestored($this->scenario->admin, $this->scenario->owner->id);
        self::assertTrue($result->cleanupPending);
        self::assertTrue($result->logRecorded);
        self::assertFalse($this->publisherExists());
        self::assertFalse($this->accountExists());
        self::assertSame(
            $this->scenario->admin->id,
            $this->core->resources()->accounts->current($this->scenario->admin)->id,
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        $cleanup->canFinish = true;
        self::assertTrue($api->cleanup($this->scenario->owner->id));
        self::assertFalse($cleanup->hasPrivateState);
        self::assertSame(3, $cleanup->calls);
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->core = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-publisher-erasure-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
        $this->target = new OwnershipTarget('publisher', $this->scenario->publisher);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}

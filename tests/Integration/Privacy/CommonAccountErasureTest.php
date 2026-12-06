<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Module\Privacy\Persistence\AccountCleanupQueries;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;

/** Erasure removes private human state while preserving genuine shared publishing identities. */
final class CommonAccountErasureTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private CoreServices $core;
    private string $provider;
    private string $directory;

    /** Exercise both an ordinary account and an account publishing under its own UUID.
     * @return iterable<string,array{bool}>
     */
    public static function personalCases(): iterable
    {
        yield 'ordinary account' => [false];
        yield 'personal publishing account' => [true];
    }

    /** @return iterable<string,array{string}> */
    public static function personalOffers(): iterable
    {
        yield 'co-ownership' => ['coown'];
        yield 'transfer' => ['transfer'];
    }

    #[DataProvider('personalCases')]
    public function testOwnErasureRemovesOnlyTheSubjectsHumanAndSolePublishingState(bool $published): void
    {
        $actor = $published ? $this->provider('Alice') : $this->accounts->active('Alice', 'alice@example.invalid');
        $event = $published ? $this->core->resources()->entries->create(
            $actor,
            $this->draft($actor->id, 'personal-event'),
        ) : null;
        $log = new ErasureLog($this->directory);
        $result = $this
            ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                $actor,
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse($this->connection->isTransactionActive());
        self::assertFalse(
            $this->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
        self::assertSame([(string) $actor->id], array_keys($log->accounts($this->accounts->clock->now())));
        if (null !== $event) {
            self::assertFalse(
                $this->connection->fetchOne(
                    'SELECT id FROM publication WHERE public_uuid=?',
                    [$event->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
        }
    }

    /** Register a human with the current configured publishing capability. */
    private function provider(string $name): AuthenticatedAccount
    {
        $actor = $this->accounts->active($name, strtolower($name) . '@example.invalid');
        $this->accounts->grant($actor, $this->provider);

        return $actor;
    }

    /** Create a private event in the requested publishing identity. */
    private function draft(Identity $publisher, string $slug): PublicationDraft
    {
        return new PublicationDraft(
            $publisher,
            'calendify.event',
            'en',
            'Invented event',
            $slug,
            '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
            'private',
            'published',
            FixedTimeDefinition::date('2026-11-16'),
        );
    }

    /** Use the actual configured security operations with only invented local credentials. */
    private function security(): SecurityServices
    {
        return new SecurityServices(
            $this->connection,
            $this->accounts->clock,
            $this->accounts->securityDirectory,
            str_repeat('synthetic-common-erasure-', 2),
        );
    }

    public function testErasureKeepsASeparateSharedManagedIdentityAndItsContentForTheAcceptedOwner(): void
    {
        $alice = $this->provider('Alice');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $api = $this->core->resources();
        $managed = $api->accounts->createManaged($alice, 'Invented shared identity', 'public');
        $api->accounts->update(
            $alice,
            $managed->id,
            $managed->version,
            AccountPatch::empty()->withPublicSlug('kept-identity')->withBiography('Shared biography')->withWebsite(
                'https://example.invalid/shared',
            ),
        );
        $event = $api->entries->create($alice, $this->draft($managed->id, 'shared-event'));
        $before = $api->accounts->profile($alice, $managed->id);
        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publisher', $managed->id);
        $state = $ownership->state($alice, $target);
        $offer = $ownership->propose(
            $alice,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $this->publishingRole(),
        );
        $ownership->accept($bob, $offer->id, $offer->version);
        $alice = $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $log = new ErasureLog($this->directory);
        $result = $this
            ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                $alice,
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
        self::assertTrue($result->logRecorded);
        self::assertFalse(
            $this->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $bob = $this->accounts->login->password('Bob', TestAccounts::PASSWORD, $this->accounts->address);
        $profile = $api->accounts->profile($bob, $managed->id);
        self::assertNotNull($profile);
        self::assertSame('managed', $profile->kind);
        self::assertNotNull($before);
        foreach (['displayName', 'biography', 'website', 'visibility', 'hasAvatar'] as $field) {
            self::assertEquals($before->$field, $profile->$field, $field);
        }
        self::assertEquals($managed->id, $profile->id);
        self::assertEquals([$bob->id], $ownership->state($bob, $target)->owners);
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_member m JOIN account a ON a.id=m.account_id WHERE a.public_uuid=?',
                [$alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertNotNull($api->entries->get($bob, $event->id));
        self::assertEquals($managed->id, $this->core->profileAddresses()->resolve($bob, 'kept-identity')?->id);
        $saved = $api->accounts->update(
            $bob,
            $managed->id,
            $profile->version,
            AccountPatch::empty()->withDisplayName('Still manageable'),
        );
        self::assertNotSame($profile->version, $saved->version);
    }

    /** Return the current consent role using its public identity and configured revision. */
    private function publishingRole(): OwnershipRole
    {
        $id = Identity::fromBytes(
            (string) $this->connection->fetchOne(
                "SELECT public_uuid FROM role WHERE role_key='calendify.publisher_owner'",
            ),
        );

        return new OwnershipRole($id, TestAccounts::roleVersionFor($this->connection, $id));
    }

    #[DataProvider('personalOffers')]
    public function testPersonalPublishingAccountCannotBeOfferedToAnotherHuman(string $mode): void
    {
        $alice = $this->provider('Alice');
        $bob = $this->provider('Bob');
        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publisher', $alice->id);
        $state = $ownership->state($alice, $target);
        try {
            $ownership->propose(
                $alice,
                $target,
                $state->version,
                $state->resourceVersion,
                $bob->id,
                $mode,
                $this->publishingRole(),
            );
            self::fail('A personal account cannot be shared or transferred.');
        } catch (DomainException $failure) {
            self::assertSame('ownership.managed_account_required', $failure->getMessage());
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ownership_offer'));
        self::assertEquals([$alice->id], $ownership->state($alice, $target)->owners);
        $event = $this->core->resources()->entries->create($alice, $this->draft($alice->id, 'still-personal'));
        self::assertNotNull($this->core->resources()->entries->get($alice, $event->id));
    }

    public function testOperatorCannotReconcileOrDelegateAnotherHumansAccount(): void
    {
        $alice = $this->provider('Alice');
        $bob = $this->provider('Bob');
        $admin = $this->accounts->login->password('Administrator', TestAccounts::PASSWORD, $this->accounts->address);
        $target = new OwnershipTarget('publisher', $alice->id);
        $state = $this->core->ownership()->state($alice, $target);
        $role = $this->publishingRole();
        foreach (
            [
                fn() => $this->core->ownership()->reconcile($admin, $target, $state->resourceVersion, $bob->id, $role),
                fn() => $this->core
                    ->roleAssignments()->assign(
                        $admin,
                        $bob->id,
                        $role->id,
                        $role->version,
                        RoleScope::publisher($alice->id),
                    ),
            ] as $index => $command
        ) {
            try {
                $command();
                self::fail('An operator cannot delegate a personal account.');
            } catch (DomainException $failure) {
                self::assertSame(
                    0 === $index ? 'ownership.managed_account_required' : 'roles.scope_missing',
                    $failure->getMessage(),
                );
            }
        }
        self::assertEquals([$alice->id], $this->core->ownership()->state($alice, $target)->owners);
    }

    public function testAcceptanceRechecksPersonalKindBeforeAnyOwnershipOrRoleChange(): void
    {
        $alice = $this->provider('Alice');
        $bob = $this->provider('Bob');
        $target = new OwnershipTarget('publisher', $alice->id);
        $store = InjectedServices::make(OwnershipQueries::class, [$this->connection]);
        $row = $store->target($target);
        $scope = $store->scope($target, (string) $row['id']);
        self::assertIsArray($scope);
        $offer = Identity::create();
        // A synthetic pending offer exercises the acceptance boundary independently of proposal validation.
        $proposer = $this->connection->fetchAssociative(
            'SELECT id,security_version FROM account WHERE id=?',
            [$row['id']],
        );
        self::assertIsArray($proposer);
        $store->insertOffer(
            $offer,
            $scope,
            $proposer,
            $this->accounts->internal($bob),
            'coown',
            (string) $row['version'],
            false,
            $this->accounts->clock
                ->now()->modify('+1 day'),
        );
        try {
            $this->core->ownership()->accept($bob, $offer, '1');
            self::fail('Acceptance cannot delegate a personal account.');
        } catch (DomainException $failure) {
            self::assertSame('ownership.managed_account_required', $failure->getMessage());
        }
        self::assertEquals([$alice->id], $this->core->ownership()->state($alice, $target)->owners);
        self::assertSame(
            'pending',
            $this->connection->fetchOne(
                'SELECT state FROM ownership_offer WHERE public_uuid=?',
                [$offer->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testSharedManagedPublisherStillRunsPrivateHostCleanupAfterCommitAndRemovesCompletedWork(): void
    {
        [$alice] = $this->sharedManaged();
        $log = new ErasureLog($this->directory);
        $participant = new class ($this->connection, $log, $this->accounts->clock) implements AccountStateCleanup {
            public int $calls = 0;

            public function __construct(
                private Connection $connection,
                private ErasureLog $log,
                private ClockInterface $clock,
            ) {}

            public function key(): string
            {
                return 'example.private-state.1';
            }

            public function assertReady(): void {}

            public function erase(Identity $account, int $limit): bool
            {
                TestCase::assertFalse($this->connection->isTransactionActive());
                TestCase::assertFalse(
                    $this->connection->fetchAssociative(
                        'SELECT kind,username,password_hash FROM account WHERE public_uuid=?',
                        [$account->bytes()],
                        [ParameterType::BINARY],
                    ),
                );
                TestCase::assertArrayHasKey((string) $account, $this->log->accounts($this->clock->now()));

                return ++$this->calls > 1;
            }
        };
        $erasure = $this->security()->accountErasure($this->accounts->hasher, $log, [$participant]);
        $result = $erasure->confirm($alice, TestAccounts::PASSWORD, $this->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertTrue($result->cleanupPending);
        $queries = new AccountCleanupQueries($this->connection);
        self::assertSame(['example.private-state.1'], $queries->participants($alice->id));
        self::assertTrue($erasure->cleanup($alice->id));
        self::assertSame([], $queries->participants($alice->id));
        self::assertSame(2, $participant->calls);
        self::assertFalse(
            $this->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    /** Establish accepted genuine ownership and real private state on a separate managed identity.
     * @return array{AuthenticatedAccount,AuthenticatedAccount,OwnershipTarget,Identity,Identity}
     */
    private function sharedManaged(bool $transfer = false, bool $accepted = true): array
    {
        $alice = $this->provider('Alice');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $api = $this->core->resources();
        $managed = $api->accounts->createManaged($alice, 'Shared identity', 'public');
        $api->accounts->update(
            $alice,
            $managed->id,
            $managed->version,
            AccountPatch::empty()->withDisplayName('Shared identity')
                ->withPublicSlug('shared-managed')->withProfileVisibility('public')->withBiography('Public biography')
                ->withWebsite('https://example.invalid/shared'),
        );
        $event = $api->entries->create($alice, $this->draft($managed->id, 'shared-event'));
        $collection = $api->collections->create(
            $alice,
            new PublicationDraft(
                $managed->id, 'calendify.calendar', 'en', 'Shared calendar', 'shared-calendar',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}', 'private', 'published',
            ),
        );
        $this->core->personalMarks()->set($alice, $event->id, 'like', true);
        $this->core->personalMarks()->set($alice, $collection->id, 'follow', true);
        $this->connection->insert('social_identity', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $this->accounts->internal($alice),
            'provider_key' => 'example.synthetic',
            'subject' => 'private-invented-provider-subject',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->connection->update(
            'account',
            ['profile' => '{"schema":"urn:calendify:payload:account-profile:1","data":{"privateMarker":"invented private metadata"}}'],
            ['id' => $this->accounts->internal($alice)],
        );
        $target = new OwnershipTarget('publisher', $managed->id);
        $ownership = $this->core->ownership();
        $state = $ownership->state($alice, $target);
        $offer = $ownership->propose(
            $alice,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            $transfer ? 'transfer' : 'coown',
            $this->publishingRole(),
        );
        if ($accepted) {
            $ownership->accept($bob, $offer->id, $offer->version);
        }
        $alice = $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);

        return [$alice, $bob, $target, $event->id, $collection->id];
    }

    public function testFailureAtPersonalAccountRemovalRollsBackPrivateDeletionOwnershipAndLogging(): void
    {
        [$alice, $bob, $target] = $this->sharedManaged();
        $before = $this->connection->fetchAssociative(
            'SELECT * FROM account WHERE public_uuid=?',
            [$alice->id->bytes()],
            [ParameterType::BINARY],
        );
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_refuse_identity_removal BEFORE DELETE ON account FOR EACH ROW
            BEGIN IF OLD.kind='user' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.rollback'; END IF; END",
        );
        $log = new ErasureLog($this->directory);
        try {
            try {
                $this
                    ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                        $alice,
                        TestAccounts::PASSWORD,
                        $this->accounts->address,
                    );
                self::fail('A failed final personal-account deletion must roll back the whole erasure.');
            } catch (Exception $failure) {
                self::assertStringContainsString('synthetic.rollback', $failure->getMessage());
            }
            self::assertSame(
                $before,
                $this->connection->fetchAssociative(
                    'SELECT * FROM account WHERE public_uuid=?',
                    [$alice->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertEqualsCanonicalizing([$alice->id, $bob->id],
                $this->core
                    ->ownership()->state($alice, $target)->owners);
            $internal = $this->accounts->internal($alice);
            foreach (
                [
                    'account_action',
                    'role_assignment',
                    'social_identity',
                    'personal_selection',
                    'collection_subscription',
                ] as $table
            ) {
                self::assertGreaterThan(
                    0,
                    (int) $this->connection->fetchOne(
                        'SELECT COUNT(*) FROM ' . $table . ' WHERE account_id=?',
                        [$internal],
                    ),
                );
            }
            self::assertSame([], $log->accounts($this->accounts->clock->now()));
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_refuse_identity_removal');
        }
    }

    public function testSharedIdentityCannotBypassAnUndeclaredPrivateAccountReference(): void
    {
        [$alice] = $this->sharedManaged();
        $this->connection->executeStatement(
            'CREATE TABLE synthetic_unhandled_shared_ref(account_id BIGINT UNSIGNED NOT NULL,
            FOREIGN KEY(account_id) REFERENCES account(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $log = new ErasureLog($this->directory);
        try {
            try {
                $this
                    ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                        $alice,
                        TestAccounts::PASSWORD,
                        $this->accounts->address,
                    );
                self::fail('Keeping a public identity cannot silently skip an unknown private-data participant.');
            } catch (DomainException $failure) {
                self::assertSame('erasure.resource_reconciliation_required', $failure->getMessage());
            }
            self::assertSame(['kind' => 'user', 'state' => 'active'],
                $this->connection->fetchAssociative(
                    'SELECT kind,state FROM account WHERE public_uuid=?',
                    [$alice->id->bytes()],
                    [ParameterType::BINARY],
                ));
            self::assertSame([], $log->accounts($this->accounts->clock->now()));
        } finally {
            $this->connection->executeStatement('DROP TABLE synthetic_unhandled_shared_ref');
        }
    }

    public function testAnAlreadyAcceptedTakeoverRetainsTheSeparateManagedPublishingIdentity(): void
    {
        [$alice, $bob, $target, $event] = $this->sharedManaged(transfer: true);
        $log = new ErasureLog($this->directory);
        $result = $this
            ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                $alice,
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
        self::assertTrue($result->logRecorded);
        $bob = $this->accounts->login->password('Bob', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertEquals([$bob->id], $this->core->ownership()->state($bob, $target)->owners);
        self::assertSame('managed', $this->core->resources()->accounts->profile($bob, $target->id)?->kind);
        self::assertNotNull($this->core->resources()->entries->get($bob, $event));
        self::assertEquals($target->id, $this->core->profileAddresses()->resolve(null, 'shared-managed')?->id);
    }

    public function testAPendingOfferAloneDoesNotCreateSharedOwnershipOrAnOwnerlessIdentity(): void
    {
        [$alice, $bob] = $this->sharedManaged(accepted: false);
        $internal = $this->accounts->internal($alice);
        $log = new ErasureLog($this->directory);
        $result = $this
            ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                $alice,
                TestAccounts::PASSWORD,
                $this->accounts->address,
            );
        self::assertTrue($result->logRecorded);
        self::assertFalse($this->connection->fetchOne('SELECT id FROM account WHERE id=?', [$internal]));
        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM role_assignment WHERE publisher_id=?', [$internal]),
        );
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ownership_offer'));
        self::assertEquals(
            $bob->id,
            $this->accounts->login->password('Bob', TestAccounts::PASSWORD, $this->accounts->address)->id,
        );
    }

    public function testUndeclaredAccountReferencesRefuseBeforeErasureOrSuccessLogging(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->connection->executeStatement(
            'CREATE TABLE synthetic_unhandled_identity_ref(account_id BIGINT UNSIGNED NOT NULL,
            FOREIGN KEY(account_id) REFERENCES account(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $log = new ErasureLog($this->directory);
        try {
            try {
                $this
                    ->security()->accountErasure($this->accounts->hasher, $log)->confirm(
                        $actor,
                        TestAccounts::PASSWORD,
                        $this->accounts->address,
                    );
                self::fail('An undeclared cascading account reference must require resolution.');
            } catch (DomainException $failure) {
                self::assertSame('erasure.resource_reconciliation_required', $failure->getMessage());
            }
            self::assertSame(
                'active',
                $this->connection->fetchOne(
                    'SELECT state FROM account WHERE public_uuid=?',
                    [$actor->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertSame([], $log->accounts($this->accounts->clock->now()));
        } finally {
            $this->connection->executeStatement('DROP TABLE synthetic_unhandled_identity_ref');
        }
    }

    protected function setUp(): void
    {
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $admin = $this->accounts->active('Administrator', 'administrator@example.invalid');
        InjectedServices::make(Installer::class, [$this->connection, $this->accounts->clock])->claimFirstAdministrator(
            $admin->id,
        );
        $this->provider = $this->accounts->role(['publisher.create'], 'calendify.provider');
        $this->core = new CoreServices($this->connection, $this->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-common-erasure-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
    }
}

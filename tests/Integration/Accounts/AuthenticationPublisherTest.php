<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\IdentityAccess\Exception\LimitExceeded;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Authentication\LoginWorkflow;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Tests\Fixtures\Access\SyntheticRoleRules;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\FixturePolicies;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\ParallelWorkers;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuthenticationPublisherTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private Accounts $publishingAccounts;
    private string $logDirectory;
    private JsonFileLogger $logs;

    public function testUsernameAndEmailUseTheSameConfirmedAccount(): void
    {
        $actor = $this->accounts->active('Alice', 'Reader@EXAMPLE.invalid');
        $again = $this->accounts->login->password(
            'READER@example.invalid',
            TestAccounts::PASSWORD,
            $this->accounts->address,
        );
        self::assertSame((string) $actor->id, (string) $again->id);
        self::assertSame('2', $again->securityVersion);
    }

    public function testPendingBlockedAndMachineAccountsDoNotGetInteractiveAccess(): void
    {
        $this->accounts->registration->request(
            new RegistrationInput('Pending', 'pending@example.invalid', TestAccounts::PASSWORD),
            $this->accounts->address,
        );
        $this->denied(
            fn() => $this->accounts->login->password('Pending', TestAccounts::PASSWORD, $this->accounts->address),
            'authentication.not_active',
        );
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->connection->update('account', ['state' => 'blocked'], ['id' => $this->accounts->internal($actor)]);
        $this->denied(
            fn() => $this->accounts->login->password('Alice', 'wrong invented password', $this->accounts->address),
            'authentication.invalid',
        );
        $this->denied(
            fn() => $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address),
            'authentication.blocked',
        );
        $this->connection->update(
            'account',
            ['state' => 'active', 'kind' => 'integration'],
            ['id' => $this->accounts->internal($actor)],
        );
        $this->denied(
            fn() => $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address),
            'authentication.invalid',
        );
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('A denied Core operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testAliasAttemptsShareTheAccountLimitAcrossAddresses(): void
    {
        $this->accounts->active('Alice', 'alice@example.invalid');
        for ($index = 0; $index < 5; ++$index) {
            $identifier = 0 === $index % 2 ? 'Alice' : 'ALICE@example.invalid';
            $this->denied(
                fn() => $this->accounts->login->password(
                    $identifier,
                    'invented wrong password',
                    new ClientAddress('192.0.2.' . ($index + 30)),
                ),
                'authentication.invalid',
            );
        }
        try {
            $this->accounts->login->password('Alice', TestAccounts::PASSWORD, new ClientAddress('192.0.2.90'));
            self::fail('The temporary account limit was bypassed.');
        } catch (LimitExceeded $failure) {
            self::assertGreaterThan(time(), $failure->retryAfter->getTimestamp());
        }
        self::assertSame('active', $this->connection->fetchOne('SELECT state FROM account'));
        self::assertSame('limited', $this->events('authentication.login')[0]['result']);
    }

    /** Actual redacted file events are shared by concurrent workers and inspected without SQL.
     * @return list<array<string,string>>
     */
    private function events(?string $action = null): array
    {
        return $this->logs->read($this->accounts->clock->now(), limit: 1000, action: $action)['items'];
    }

    public function testSuccessfulLoginResetsFailuresAndRehashesSupportedOlderHash(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $older = password_hash(TestAccounts::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->connection->update('account', ['password_hash' => $older], ['id' => $this->accounts->internal($actor)]);
        for ($index = 0; $index < 4; ++$index) {
            $this->denied(
                fn() => $this->accounts->login->password('Alice', 'invented wrong password', $this->accounts->address),
                'authentication.invalid',
            );
        }
        $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        $new = (string) $this->connection->fetchOne('SELECT password_hash FROM account');
        self::assertNotSame($older, $new);
        self::assertFalse($this->accounts->hasher->needsRehash($new));
        $this->denied(
            fn() => $this->accounts->login->password(
                'Alice',
                'another invented wrong password',
                $this->accounts->address,
            ),
            'authentication.invalid',
        );
    }

    public function testChangedCredentialSnapshotCannotCompleteLogin(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $store = InjectedServices::make(LoginWorkflow::class, [$this->connection]);
        $candidate = $store->candidate('Alice');
        self::assertIsArray($candidate);
        $other = SyntheticDatabase::connect(operationLogger: $this->logs);
        $other->update(
            'account',
            ['password_hash' => $this->accounts->hasher->hash('a different invented password')],
            ['id' => $this->accounts->internal($actor)],
        );
        $other->close();
        $this->denied(fn() => $store->complete($candidate, null, $this->accounts->clock->now()),
            'authentication.invalid');
    }

    public function testOrdinaryAccountNeedsAnExplicitPublisherCreateGrant(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->denied(fn() => $this->publishingAccounts->createManaged($actor, 'Invented publisher'), 'access.denied');
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        $this->accounts->grant($actor, $this->accounts->role(['publisher.create']));
        $result = $this->publishingAccounts->createManaged($actor, 'Invented publisher');
        self::assertSame('1', $result->version);
        self::assertSame('Invented publisher', $this->publishingAccounts->profile($actor, $result->id)?->displayName);
        self::assertNull($this->publishingAccounts->profile(null, $result->id));
    }

    public function testPublisherAudienceAndPrivateReadAreSeparateFromManagement(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $manager = $this->accounts->active('Bob', 'bob@example.invalid');
        $private = $this->publishingAccounts->createManaged($owner, 'Invented private publisher');
        $this->accounts->grant($manager, $this->accounts->role(['publisher.manage']), $private->id);
        self::assertNull($this->publishingAccounts->profile($manager, $private->id));
        $updated = $this->publishingAccounts->update(
            $manager,
            $private->id,
            '1',
            AccountPatch::empty()->withDisplayName('Invented replacement'),
        );
        self::assertSame('2', $updated->version);
        self::assertSame(['id', 'version'], array_keys(get_object_vars($updated)));
        self::assertNull($this->publishingAccounts->profile($manager, $private->id));
        $registered = $this->publishingAccounts->createManaged($owner, 'Invented registered publisher', 'registered');
        self::assertNull($this->publishingAccounts->profile(null, $registered->id));
        self::assertNotNull($this->publishingAccounts->profile($manager, $registered->id));
        $public = $this->publishingAccounts->createManaged($owner, 'Invented public publisher', 'public');
        self::assertNotNull($this->publishingAccounts->profile(null, $public->id));
    }

    private function provider(string $username, string $email): AuthenticatedAccount
    {
        $actor = $this->accounts->active($username, $email);
        $this->accounts->grant($actor, $this->accounts->role(['publisher.create']));

        return $actor;
    }

    public function testScopedManagerCannotChangeAnotherPublisherAndStaleVersionCannotWrite(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $manager = $this->accounts->active('Bob', 'bob@example.invalid');
        $first = $this->publishingAccounts->createManaged($owner, 'Invented first');
        $second = $this->publishingAccounts->createManaged($owner, 'Invented second');
        $this->accounts->grant($manager, $this->accounts->role(['publisher.manage']), $first->id);
        $this->denied(
            fn() => $this->publishingAccounts->update(
                $manager,
                $second->id,
                '1',
                AccountPatch::empty()->withDisplayName('Attempted replacement'),
            ),
            'resource.not_found',
        );
        $this->publishingAccounts->update(
            $manager,
            $first->id,
            '1',
            AccountPatch::empty()->withDisplayName('Accepted replacement'),
        );
        $this->denied(
            fn() => $this->publishingAccounts->update(
                $manager,
                $first->id,
                '1',
                AccountPatch::empty()->withDisplayName('Stale replacement'),
            ),
            'write.precondition_failed',
        );
        self::assertSame('Accepted replacement', $this->publishingAccounts->profile($owner, $first->id)?->displayName);
    }

    public function testPermissionRemovalAffectsAnAlreadyAuthenticatedOwner(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Invented private');
        $rules = FixturePolicies::roles($this->connection);
        self::assertInstanceOf(SyntheticRoleRules::class, $rules);
        $rules->define(
            'calendify.publisher_owner',
            array_values(
                array_diff(
                    $rules->permissions('calendify.publisher_owner'),
                    ['publisher.manage', 'publisher.read_private'],
                ),
            ),
        );
        self::assertNull($this->publishingAccounts->profile($owner, $publisher->id));
        $this->denied(
            fn() => $this->publishingAccounts->update(
                $owner,
                $publisher->id,
                '1',
                AccountPatch::empty()->withDisplayName('Denied replacement'),
            ),
            'resource.not_found',
        );
    }

    public function testGlobalManagementDoesNotGrantPrivateReadingOrPublisherCreation(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $manager = $this->accounts->active('Bob', 'bob@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Invented private');
        $this->accounts->grant($manager, $this->accounts->role(['publisher.manage']));
        self::assertNull($this->publishingAccounts->profile($manager, $publisher->id));
        $this->publishingAccounts->update(
            $manager,
            $publisher->id,
            '1',
            AccountPatch::empty()->withDisplayName('Explicitly managed replacement'),
        );
        $this->denied(fn() => $this->publishingAccounts->createManaged($manager, 'Denied implicit provider'),
            'access.denied');
        self::assertNull($this->publishingAccounts->profile($manager, $publisher->id));
    }

    public function testPaddedPermissionDoesNotAcquireAnExactAction(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $other = $this->accounts->active('Bob', 'bob@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Invented private');
        $this->accounts->grant($other, $this->accounts->role(['publisher.manage ']), $publisher->id);
        $this->denied(
            fn() => $this->publishingAccounts->update(
                $other,
                $publisher->id,
                '1',
                AccountPatch::empty()->withDisplayName('Denied replacement'),
            ),
            'resource.not_found',
        );
    }

    public function testLogoutEverywhereImmediatelyInvalidatesExistingContext(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Invented private');
        InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock])->logoutEverywhere($owner);
        $this->denied(fn() => $this->publishingAccounts->profile($owner, $publisher->id),
            'authentication.no_longer_valid');
        $again = $this->accounts->login->password('Alice', TestAccounts::PASSWORD, $this->accounts->address);
        self::assertSame('3', $again->securityVersion);
        self::assertNotNull($this->publishingAccounts->profile($again, $publisher->id));
    }

    public function testBlockedAndIntegrationAccountsCannotCreatePublisherOwnership(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $this->connection->update('account', ['kind' => 'integration'], ['id' => $this->accounts->internal($owner)]);
        $this->denied(fn() => $this->publishingAccounts->createManaged($owner, 'Denied machine owner'),
            'authentication.no_longer_valid');
        $this->connection->update(
            'account',
            ['kind' => 'user', 'state' => 'blocked'],
            ['id' => $this->accounts->internal($owner)],
        );
        $this->denied(fn() => $this->publishingAccounts->createManaged($owner, 'Denied blocked owner'),
            'authentication.no_longer_valid');
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
    }

    public function testFailedOwnerGrantRollsBackPublisherAndAudit(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $this->connection->executeStatement(
            "CREATE TRIGGER synthetic_fail_publisher_grant BEFORE INSERT ON role_assignment FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.injected_grant_failure'",
        );
        try {
            $this->publishingAccounts->createManaged($owner, 'Invented rollback');
            self::fail('A failed owner grant committed a publisher.');
        } catch (DriverException) {
            self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
            self::assertSame([], $this->events('publisher.create'));
        } finally {
            $this->connection->executeStatement('DROP TRIGGER synthetic_fail_publisher_grant');
        }
    }

    public function testLoginAuditNeverStoresRawCredentialsAddressesOrInputs(): void
    {
        $this->accounts->active('Alice', 'alice@example.invalid');
        $this->denied(
            fn() => $this->accounts->login->password(
                'missing@example.invalid',
                'an invented wrong secret',
                $this->accounts->address,
            ),
            'authentication.invalid',
        );
        $stored = json_encode($this->events(), JSON_THROW_ON_ERROR);
        foreach (
            [
                'Alice',
                'alice@example.invalid',
                'missing@example.invalid',
                TestAccounts::PASSWORD,
                'an invented wrong secret',
                '192.0.2.21',
            ] as $sensitive
        ) {
            self::assertStringNotContainsString($sensitive, $stored);
        }
    }

    public function testConcurrentPublisherEditsWithOneVersionHaveOneWinner(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Invented original');
        $workers = [];
        foreach (['First edit', 'Second edit'] as $name) {
            $workers[] = function () use ($owner, $publisher, $name): string {
                $connection = SyntheticDatabase::connect(operationLogger: $this->logs);
                try {
                    InjectedServices::make(Accounts::class, [$connection, $this->accounts->clock])->update(
                        $owner,
                        $publisher->id,
                        '1',
                        AccountPatch::empty()->withDisplayName($name),
                    );

                    return 'updated';
                } catch (DomainException $failure) {
                    if ('write.precondition_failed' !== $failure->getMessage()) {
                        throw $failure;
                    }

                    return 'stale';
                } finally {
                    $connection->close();
                }
            };
        }
        $this->connection->close();
        $results = ParallelWorkers::run($workers);
        $this->connection = SyntheticDatabase::connect(operationLogger: $this->logs);
        $this->publishingAccounts = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock],
        );
        sort($results);
        self::assertSame(['stale', 'updated'], $results);
        self::assertSame('2', $this->publishingAccounts->profile($owner, $publisher->id)?->version);
        $writes = $this->events('account.update');
        self::assertCount(1, $writes);
        self::assertSame((string) $publisher->id, $writes[0]['resource']);
        self::assertSame('2', $writes[0]['resourceVersion']);
    }

    public function testIndependentPublisherProfilePreservesAudienceAndBlindManagement(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Independent publisher');
        $saved = $this->publishingAccounts->update(
            $owner,
            $publisher->id,
            '1',
            AccountPatch::empty()->withDisplayName('Festival')->withBiography("Independent biography\nSecond line")
                ->withWebsite('https://example.invalid/festival'),
        );
        $profile = $this->publishingAccounts->profile($owner, $publisher->id);
        self::assertNotNull($profile);
        self::assertSame(['Festival', "Independent biography\nSecond line", 'https://example.invalid/festival', false],
            [$profile->displayName, $profile->biography, $profile->website, $profile->hasAvatar]);
        self::assertNull($this->publishingAccounts->profile(null, $publisher->id));
        $manager = $this->accounts->active('Manager', 'manager@example.invalid');
        $this->accounts->grant($manager, $this->accounts->role(['publisher.manage']), $publisher->id);
        self::assertNull($this->publishingAccounts->profile($manager, $publisher->id));
        self::assertSame($saved->version, $this->publishingAccounts->currentVersion($manager, $publisher->id)->version);
        $renamed = $this->publishingAccounts->update(
            $manager,
            $publisher->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Renamed festival'),
        );
        $retained = $this->publishingAccounts->profile($owner, $publisher->id);
        self::assertNotNull($retained);
        self::assertSame($profile->biography, $retained->biography);
        self::assertSame($profile->website, $retained->website);
        $this->denied(
            fn() => $this->publishingAccounts->update(
                $owner,
                $publisher->id,
                $saved->version,
                AccountPatch::empty()->withDisplayName('Stale')->withBiography('')->withoutWebsite(),
            ),
            'write.precondition_failed',
        );
        $cleared = $this->publishingAccounts->update(
            $manager,
            $publisher->id,
            $renamed->version,
            AccountPatch::empty()->withDisplayName('Festival')->withBiography('')->withoutWebsite(),
        );
        $empty = $this->publishingAccounts->profile($owner, $publisher->id);
        self::assertNotNull($empty);
        self::assertSame($cleared->version, $empty->version);
        self::assertSame('', $empty->biography);
        self::assertNull($empty->website);
        self::assertNull($this->publishingAccounts->profile($manager, $publisher->id));
        $audit = serialize($this->events());
        self::assertStringNotContainsString('Independent biography', $audit);
    }

    public function testPublisherProfileRejectsInvalidWebsitesAndReturnsTheCompleteValidBiography(): void
    {
        $owner = $this->provider('Alice', 'alice@example.invalid');
        $publisher = $this->publishingAccounts->createManaged($owner, 'Public festival', 'public');
        foreach (
            [
                'javascript:alert(1)',
                'https://user:password@example.invalid',
                'https://example.invalid/' . str_repeat('x', 2048),
            ] as $website
        ) {
            try {
                $this->publishingAccounts->update(
                    $owner,
                    $publisher->id,
                    '1',
                    AccountPatch::empty()->withDisplayName('Festival')->withBiography('')->withWebsite($website),
                );
                self::fail('Invalid website accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('account.invalid_settings', $failure->getMessage());
            }
        }
        $saved = $this->publishingAccounts->update(
            $owner,
            $publisher->id,
            '1',
            AccountPatch::empty()->withDisplayName('Festival')->withBiography(str_repeat('x', 8000))->withoutWebsite(),
        );
        $profile = $this->publishingAccounts->profile(null, $publisher->id);
        self::assertNotNull($profile);
        self::assertSame($saved->version, $profile->version);
        self::assertSame(str_repeat('x', 8000), $profile->biography);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logDirectory = sys_get_temp_dir() . '/calendify-auth-publisher-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
        $this->logs = new JsonFileLogger($this->logDirectory);
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        // Cost5 keeps the real cost4 -> cost5 older-rehash assertion meaningful.
        $this->accounts = new TestAccounts($this->connection, passwordCost: 5);
        $this->accounts->role(['publisher.manage', 'publisher.read_private'], 'calendify.publisher_owner');
        $this->publishingAccounts = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->logDirectory);
        }
    }
}

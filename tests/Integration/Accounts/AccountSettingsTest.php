<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class AccountSettingsTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private RecordingOperationLogger $logs;

    public function testOrdinaryOwnerCanPersistPrivateDefaultsAndReadThemFromAnotherConnection(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $before = $api->accounts->settings($owner);
        self::assertSame('private', $before->profileVisibility);
        self::assertSame('', $before->displayName);
        self::assertSame('UTC', $before->preferences->timezone);
        $preferences = new AccountPreferences('de', 'Europe/Berlin', 'dark', 'calendar', 0, true);
        $saved = $api->accounts->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Invented Alice')->withProfileVisibility('registered')
                ->withPreferences($preferences)->withoutBiography()->withoutWebsite(),
        );
        self::assertNotSame($before->version, $saved->version);
        $other = SyntheticDatabase::connect();
        $fresh = (new CoreFactory($other, $this->accounts->clock))->resources()->accounts->settings($owner);
        self::assertSame(['id', 'version'], array_keys(get_object_vars($saved)));
        self::assertEquals($saved->id, $fresh->id);
        self::assertSame($saved->version, $fresh->version);
        self::assertSame('Invented Alice', $fresh->displayName);
        self::assertSame('registered', $fresh->profileVisibility);
        self::assertEquals($preferences, $fresh->preferences);
        $other->close();
        self::assertSame(
            $saved->version,
            $api->accounts->update(
                $owner,
                $owner->id,
                $saved->version,
                AccountPatch::empty()->withDisplayName('Invented Alice')->withProfileVisibility('registered')
                    ->withPreferences($preferences)->withoutBiography()->withoutWebsite(),
            )->version,
        );
        self::assertCount(1, $this->logs->matching('account.update'));
        self::assertSame($owner->securityVersion, $api->accounts->current($owner)->securityVersion);
    }

    public function testProfileAndExtensionDataArePreservedWithoutExposingPrivateRawPayloads(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $internal = $this->accounts->internal($owner);
        $this->connection->executeStatement('UPDATE account SET profile=?,preferences=? WHERE id=?', [
            '{"schema":"urn:calendify:payload:account-profile:1","data":{"termsAcceptedAt":"2026-10-25T12:00:00Z","biography":"Retained text","extensions":{"example.profile":{"schema":"urn:example:profile:1","data":{"value":7}}}}}',
            '{"schema":"urn:calendify:payload:account-preferences:1","data":{"extensions":{"example.preferences":{"schema":"urn:example:preferences:1","data":{"value":8}}}}}',
            $internal,
        ]);
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $before = $api->accounts->settings($owner);
        $result = $api->accounts->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Changed name')->withProfileVisibility('public')->withPreferences(
                new AccountPreferences(),
            ),
        );
        self::assertSame(['id', 'version'], array_keys(get_object_vars($result)));
        $row = $this->connection->fetchAssociative('SELECT profile,preferences FROM account WHERE id=?', [$internal]);
        self::assertIsArray($row);
        $profile = json_decode((string) $row['profile'], true, flags: \JSON_THROW_ON_ERROR)['data'];
        $preferences = json_decode((string) $row['preferences'], true, flags: \JSON_THROW_ON_ERROR)['data'];
        self::assertSame('Retained text', $profile['biography']);
        self::assertSame('2026-10-25T12:00:00Z', $profile['termsAcceptedAt']);
        self::assertSame(7, $profile['extensions']['example.profile']['data']['value']);
        self::assertSame(8, $preferences['extensions']['example.preferences']['data']['value']);
    }

    public function testProfileEditorPublishesEscapedTextAndClearsWebsiteWithoutLosingMetadata(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $before = $api->settings($owner);
        $saved = $api->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Alice')->withProfileVisibility('public')->withPreferences(
                new AccountPreferences(),
            )->withBiography("Invented <script>text</script>\nSecond line")->withWebsite(
                'https://example.invalid/profile',
            ),
        );
        $public = $api->profile(null, $owner->id);
        self::assertNotNull($public);
        $savedSettings = $api->settings($owner);
        self::assertSame($savedSettings->biography, $public->biography);
        self::assertSame('https://example.invalid/profile', $public->website);
        $clear = $api->update(
            $owner,
            $owner->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Alice')->withProfileVisibility('public')->withPreferences(
                $savedSettings->preferences,
            )->withBiography('')->withWebsite(''),
        );
        $cleared = $api->settings($owner);
        self::assertSame($clear->version, $cleared->version);
        self::assertNull($cleared->website);
        self::assertSame('', $cleared->biography);
        self::assertSame(
            $cleared->version,
            $api->update(
                $owner,
                $owner->id,
                $cleared->version,
                AccountPatch::empty()->withDisplayName('Alice')->withProfileVisibility('public')->withPreferences(
                    $cleared->preferences,
                )->withBiography('')->withWebsite(''),
            )->version,
        );
    }

    public function testUnsafeWebsiteCannotPublishOrPartiallySaveProfile(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $before = $api->settings($owner);
        foreach (
            [
                'javascript:alert(1)',
                'https://user:secret@example.invalid/',
                'https://example.invalid/' . str_repeat('a', 2048),
            ] as $website
        ) {
            try {
                $api->update(
                    $owner,
                    $owner->id,
                    $before->version,
                    AccountPatch::empty()->withDisplayName('Changed')->withProfileVisibility('public')->withPreferences(
                        $before->preferences,
                    )->withBiography('Changed')->withWebsite($website),
                );
                self::fail('Unsafe website was accepted.');
            } catch (InvalidArgumentException $failure) {
                self::assertSame('account.invalid_settings', $failure->getMessage());
            }
            self::assertEquals($before, $api->settings($owner));
        }
    }

    public function testStaleUpdateCannotOverwriteAnotherDevice(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $before = $api->accounts->settings($owner);
        $api->accounts->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('First device')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        try {
            $api->accounts->update(
                $owner,
                $owner->id,
                $before->version,
                AccountPatch::empty()->withDisplayName('Stale device')->withProfileVisibility('public')
                    ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
            );
            self::fail('Stale settings overwrote the first device.');
        } catch (DomainException $failure) {
            self::assertSame('write.precondition_failed', $failure->getMessage());
        }
        self::assertSame('First device', $api->accounts->settings($owner)->displayName);
    }

    public function testOwnerCannotSelectAnotherAccountsSettingsAndRevokedActorFails(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $before = $api->accounts->settings($alice);
        $api->accounts->update(
            $alice,
            $alice->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Private Alice')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        self::assertSame('', $api->accounts->settings($bob)->displayName);
        self::assertSame((string) $bob->id, (string) $api->accounts->settings($bob)->id);
        $api->accounts->logoutEverywhere($alice);
        $this->expectException(AuthenticationDenied::class);
        $api->accounts->settings($alice);
    }

    public function testInvalidProfileUpdateRollsBackAllSettings(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources();
        $before = $api->accounts->settings($owner);
        try {
            $api->accounts->update(
                $owner,
                $owner->id,
                $before->version,
                AccountPatch::empty()->withDisplayName("invalid\0name")->withProfileVisibility('public')
                    ->withPreferences(new AccountPreferences(theme: 'dark'))->withoutBiography()->withoutWebsite(),
            );
            self::fail('Invalid profile saved.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('account.invalid_settings', $failure->getMessage());
        }
        self::assertEquals($before, $api->accounts->settings($owner));
    }

    public function testCommittedSettingsAreCurrentBeyondAnEarlierSchemaSnapshot(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $before = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->settings($owner);
        $this->connection->close();
        $result = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $before): string {
                $connection = SyntheticDatabase::connect();
                $api = (new CoreFactory($connection, new MockClock('2026-11-01T12:00:00Z')))->resources();
                $api->accounts->update(
                    $owner,
                    $owner->id,
                    $before->version,
                    AccountPatch::empty()->withDisplayName('Current device')->withProfileVisibility('private')
                        ->withPreferences(new AccountPreferences(theme: 'dark'))->withoutBiography()->withoutWebsite(),
                );
                $connection->close();

                return 'committed';
            },
            static function (InstallationQueryGate $gate) use ($owner): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                $value = (new CoreFactory(
                    $connection, new MockClock('2026-11-01T12:00:00Z'),
                ))->resources()->accounts->settings($owner);
                $connection->close();

                return $value->displayName . ':' . $value->preferences->theme;
            },
        );
        self::assertSame(['committed', 'Current device:dark'], $result);
    }

    public function testMalformedPersistedPreferencesCannotBecomeDefaultSuccess(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->connection->executeStatement('UPDATE account SET preferences=? WHERE id=?', [
            '{"schema":"urn:calendify:payload:account-preferences:1","data":{"notifications":null}}',
            $this->accounts->internal($owner),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('account.settings_unavailable');
        (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts->settings($owner);
    }

    public function testServiceIdentityHasNoPersonalSettingsCapability(): void
    {
        $this->connection->close();
        $scenario = new PublicationScenario();
        $this->connection = $scenario->connection;
        $this->accounts = $scenario->accounts;
        $admin = $scenario->admin;
        $factory = new CoreFactory($this->connection, $this->accounts->clock);
        $scope = RoleScope::publisher($scenario->publisher);
        $service = $factory->serviceAccounts()->create($admin, 'SettingsWorker');
        $role = $this->accounts->role(['publication.read']);
        $roleId = Identity::fromBytes(
            (string) $this->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $factory
            ->roleAssignments()->assign(
                $admin,
                $service,
                $roleId,
                TestAccounts::roleVersionFor($this->connection, $roleId),
                $scope,
            );
        $credential = $factory
            ->clientCredentials(86400)->issue(
                $admin,
                $service,
                $scope,
                ['publication.read'],
                new DateTimeImmutable('+1 hour'),
            );
        $actor = (new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->connection]),
            $this->accounts->limits))->authenticate($credential->secret->reveal(), $this->accounts->address)->actor;
        $this->expectException(AuthorizationDenied::class);
        $factory->resources()->accounts->settings($actor);
    }

    public function testExistingUnsignedExtensionNumberIsNotReencodedThroughPHP(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->connection->executeStatement('UPDATE account SET profile=? WHERE id=?', [
            '{"schema":"urn:calendify:payload:account-profile:1","data":{"extensions":{"example.profile":{"schema":"urn:example:profile:1","data":{"value":18446744073709551615}}}}}',
            $this->accounts->internal($owner),
        ]);
        $path = '$.data.extensions."example.profile".data.value';
        self::assertSame('18446744073709551615', $this->extensionNumber($path));
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $before = $api->settings($owner);
        $api->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Changed name')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        self::assertSame('18446744073709551615', $this->extensionNumber($path));
    }

    /** @phpstan-impure Reads the current database value across writes. */
    private function extensionNumber(string $path): string
    {
        return (string) $this->connection->fetchOne('SELECT JSON_UNQUOTE(JSON_EXTRACT(profile,?)) FROM account', [$path],
        );
    }

    public function testExistingLargeExtensionMetadataRemainsWithinSharedPayloadPolicy(): void
    {
        $owner = $this->accounts->active('Alice', 'alice@example.invalid');
        $text = str_repeat('a', 70000);
        $preferences = json_encode([
            'schema' => 'urn:calendify:payload:account-preferences:1',
            'data' => [
                'extensions' => [
                    'example.preferences' => [
                        'schema' => 'urn:example:preferences:1',
                        'data' => ['text' => $text],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);
        $this->connection->executeStatement(
            'UPDATE account SET preferences=? WHERE id=?',
            [$preferences, $this->accounts->internal($owner)],
        );
        $api = (new CoreFactory($this->connection, $this->accounts->clock))->resources()->accounts;
        $before = $api->settings($owner);
        $api->update(
            $owner,
            $owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Changed name')->withProfileVisibility('private')->withPreferences(
                new AccountPreferences(theme: 'dark'),
            )->withoutBiography()->withoutWebsite(),
        );
        $retained = (string) $this->connection->fetchOne(
            'SELECT JSON_UNQUOTE(JSON_EXTRACT(preferences,?)) FROM account',
            ['$.data.extensions."example.preferences".data.text'],
        );
        self::assertSame(70000, \strlen($retained));
        self::assertSame(hash('sha256', $text), hash('sha256', $retained));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->connection = SyntheticDatabase::recreate(operationLogger: $this->logs);
        $this->accounts = new TestAccounts($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }
}

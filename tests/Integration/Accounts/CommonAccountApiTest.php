<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Profile\ProfileAddresses;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** The same aggregate operation serves human and managed profiles without reading private settings for managers. */
final class CommonAccountApiTest extends TestCase
{
    private Connection $connection;
    private TestAccounts $accounts;
    private Accounts $api;

    public function testHumanProfileAndPreferencesUseOneVersionAndPreserveUntouchedMetadata(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $before = $this->api->settings($actor);
        $internal = $this->accounts->internal($actor);
        $metadata = '{"schema":"urn:calendify:payload:account-profile:1","data":{"termsAcceptedAt":"2026-11-16T00:00:00Z","extensions":{"example.profile":{"schema":"urn:example:profile:1","data":{"value":7}}}}}';
        $this->connection->update('account', ['profile' => $metadata], ['id' => $internal]);
        $storedMetadata = $this->connection->fetchOne('SELECT profile FROM account WHERE id=?', [$internal]);
        $preferences = new AccountPreferences('de', 'Europe/Berlin', 'dark', 'calendar', 0, true);
        $saved = $this->api->update(
            $actor,
            $actor->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Invented Alice')
                ->withProfileVisibility('public')->withBiography('A profile')->withWebsite(
                    'https://example.invalid/alice',
                )->withPreferences($preferences),
        );
        self::assertSame((string) ((int) $before->version + 1), $saved->version);
        self::assertSame(['id', 'version'], array_keys(get_object_vars($saved)));
        $settings = $this->api->settings($actor);
        self::assertEquals($preferences, $settings->preferences);
        self::assertSame($saved->version, $settings->version);
        self::assertSame(
            $storedMetadata,
            $this->connection->fetchOne('SELECT profile FROM account WHERE id=?', [$internal]),
        );
        $profile = $this->api->profile(null, $actor->id);
        self::assertNotNull($profile);
        self::assertSame('Invented Alice', $profile->displayName);
        self::assertSame('user', $profile->kind);
        self::assertSame(['id', 'displayName', 'visibility', 'version', 'biography', 'website', 'hasAvatar', 'kind'],
            array_keys(get_object_vars($profile)));
        self::assertSame(
            $saved->version,
            $this->api->update($actor, $actor->id, $saved->version, AccountPatch::empty())->version,
        );
        $cleared = $this->api->update(
            $actor,
            $actor->id,
            $saved->version,
            AccountPatch::empty()->withoutBiography()->withoutWebsite(),
        );
        self::assertNotSame($saved->version, $cleared->version);
        self::assertSame('', $this->api->settings($actor)->biography);
        self::assertNull($this->api->settings($actor)->website);
        self::assertSame('Invented Alice', $this->api->settings($actor)->displayName);
    }

    public function testManagedProfileUsesTheSamePatchAndNeverAcceptsPrivatePreferences(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->accounts->grant($actor, $this->accounts->role(['publisher.create']));
        $managed = $this->api->createManaged($actor, 'Invented festival', 'public');
        $profile = $this->api->profile(null, $managed->id);
        self::assertNotNull($profile);
        self::assertSame('managed', $profile->kind);
        self::assertSame('Invented festival', $profile->displayName);
        $saved = $this->api->update(
            $actor,
            $managed->id,
            $managed->version,
            AccountPatch::empty()->withDisplayName('Updated festival')->withBiography('Public text'),
        );
        self::assertSame('2', $saved->version);
        try {
            $this->api->update(
                $actor,
                $managed->id,
                $saved->version,
                AccountPatch::empty()->withDisplayName('Must roll back')->withPreferences(new AccountPreferences('de')),
            );
            self::fail('A managed profile has no human preference owner.');
        } catch (AuthorizationDenied) {
            self::assertSame('Updated festival', $this->api->profile(null, $managed->id)?->displayName);
            self::assertSame($saved->version, $this->api->currentVersion($actor, $managed->id)->version);
        }
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
    }

    public function testOtherHumanPreferencesAndProfileStayOwnerOnlyEvenWithGlobalPublishingRights(): void
    {
        $alice = $this->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->accounts->active('Bob', 'bob@example.invalid');
        $this->accounts->grant($bob, $this->accounts->role(['publisher.manage']));
        $before = $this->api->settings($alice);
        $this->expectException(AuthorizationDenied::class);
        $this->api->update($bob, $alice->id, $before->version, AccountPatch::empty()->withDisplayName('Forbidden'));
    }

    public function testStaleVersionAndInvalidProfileCannotPartiallyWrite(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $before = $this->api->settings($actor);
        foreach (
            [
                ['0', 'https://example.invalid/', 'write.precondition_failed'],
                [$before->version, 'javascript:alert(1)', 'account.invalid_settings'],
            ] as [$version, $website, $error]
        ) {
            try {
                $this->api->update(
                    $actor,
                    $actor->id,
                    $version,
                    AccountPatch::empty()->withDisplayName('Must not persist')->withWebsite($website),
                );
                self::fail('An invalid aggregate patch must fail.');
            } catch (DomainException|InvalidArgumentException $failure) {
                self::assertSame($error, $failure->getMessage());
                self::assertSame($before->version, $this->api->settings($actor)->version);
                self::assertSame($before->displayName, $this->api->settings($actor)->displayName);
            }
        }
    }

    public function testOneFixedAddressNamespaceIsUpdatedThroughTheAggregateAndCannotBeReassigned(): void
    {
        $actor = $this->accounts->active('Alice', 'alice@example.invalid');
        $this->accounts->grant($actor, $this->accounts->role(['publisher.create']));
        $before = $this->api->settings($actor);
        $claimed = $this->api->update(
            $actor,
            $actor->id,
            $before->version,
            AccountPatch::empty()->withProfileVisibility('public')->withPublicSlug('Alice-Events'),
        );
        $addresses = InjectedServices::make(ProfileAddresses::class, [$this->connection]);
        self::assertSame('alice-events', $addresses->get(null, $actor->id)?->slug);
        self::assertEquals($actor->id, $addresses->resolve(null, 'ALICE-EVENTS')?->id);
        self::assertSame(
            $claimed->version,
            $this->api->update(
                $actor,
                $actor->id,
                $claimed->version,
                AccountPatch::empty()->withPublicSlug('Alice-Events'),
            )->version,
        );
        foreach (
            [
                AccountPatch::empty()->withPublicSlug('different'),
                AccountPatch::empty()->withoutPublicSlug(),
            ] as $patch
        ) {
            try {
                $this->api->update($actor, $actor->id, $claimed->version, $patch->withDisplayName('Must roll back'));
                self::fail('An established public address must stay fixed.');
            } catch (DomainException $failure) {
                self::assertSame('profile.address_fixed', $failure->getMessage());
                self::assertSame($claimed->version, $this->api->settings($actor)->version);
            }
        }
        $managed = $this->api->createManaged($actor, 'Invented festival', 'public');
        try {
            $this->api->update(
                $actor,
                $managed->id,
                $managed->version,
                AccountPatch::empty()->withDisplayName('Must roll back')->withPublicSlug('alice-events'),
            );
            self::fail('Human and managed accounts share one unique address namespace.');
        } catch (DomainException $failure) {
            self::assertSame('profile.address_unavailable', $failure->getMessage());
            self::assertSame('Invented festival', $this->api->profile(null, $managed->id)?->displayName);
            self::assertSame('1', $this->api->currentVersion($actor, $managed->id)->version);
        }
        $private = $this->api->update(
            $actor,
            $actor->id,
            $claimed->version,
            AccountPatch::empty()->withProfileVisibility('private'),
        );
        self::assertNull($addresses->resolve(null, 'alice-events'));
        self::assertSame('alice-events', $addresses->get($actor, $actor->id)?->slug);
        self::assertNotSame($claimed->version, $private->version);
    }

    protected function setUp(): void
    {
        $this->connection = SyntheticDatabase::recreate();
        $this->accounts = new TestAccounts($this->connection);
        $this->api = InjectedServices::make(Accounts::class, [$this->connection, $this->accounts->clock]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }
}

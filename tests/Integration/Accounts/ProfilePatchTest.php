<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ProfilePatchTest extends TestCase
{
    private PublicationScenario $s;

    public function testAccountSparseUpdateIsAtomicWithOneRevisionAndRetainedPayload(): void
    {
        $api = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock]);
        $before = $api->settings($this->s->owner);
        $preferences = new AccountPreferences('de');
        $patch = AccountPatch::empty()->withDisplayName('Invented name')->withPreferences($preferences)->withBiography(
            'Retained text',
        )->withWebsite('https://example.invalid/');
        $next = $api->update($this->s->owner, $this->s->owner->id, $before->version, $patch);
        self::assertSame((string) ((int) $before->version + 1), $next->version);
        $settings = $api->settings($this->s->owner);
        self::assertSame('Invented name', $settings->displayName);
        self::assertSame('private', $settings->profileVisibility);
        self::assertSame(['id', 'version'], array_keys(get_object_vars($next)));
        self::assertSame(
            $next->version,
            $api->update($this->s->owner, $this->s->owner->id, $next->version, $patch)->version,
        );
        $clear = $api->update(
            $this->s->owner,
            $this->s->owner->id,
            $next->version,
            AccountPatch::empty()->withoutWebsite(),
        );
        $cleared = $api->settings($this->s->owner);
        self::assertSame($clear->version, $cleared->version);
        self::assertNull($cleared->website);
        self::assertSame('Retained text', $cleared->biography);
        self::assertEquals($preferences, $cleared->preferences);
        try {
            $api->update(
                $this->s->owner,
                $this->s->owner->id,
                $next->version,
                AccountPatch::empty()->withDisplayName('Stale'),
            );
            self::fail('Stale version accepted.');
        } catch (DomainException $e) {
            self::assertSame('write.precondition_failed', $e->getMessage());
        }
        self::assertEquals($cleared, $api->settings($this->s->owner));
    }

    public function testExplicitAccountIdentityRetainsOwnerOnlySettingsAuthorization(): void
    {
        $api = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock]);
        $other = $this->s->accounts->active('OtherSettings', 'other-settings@example.invalid');
        $ownerBefore = $api->settings($this->s->owner);
        $otherBefore = $api->settings($other);
        try {
            $api->update(
                $this->s->owner,
                $other->id,
                $otherBefore->version,
                AccountPatch::empty()->withDisplayName('Must not cross accounts'),
            );
            self::fail('The explicit aggregate identity must never widen owner settings access.');
        } catch (DomainException $failure) {
            self::assertSame('resource.not_found', $failure->getMessage());
        }
        self::assertEquals($ownerBefore, $api->settings($this->s->owner));
        self::assertEquals($otherBefore, $api->settings($other));
    }

    public function testManagedAccountSparseUpdateKeepsOtherFieldsAndCurrentAuthorization(): void
    {
        $api = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock]);
        $id = $this->s->publisher;
        $outsider = $this->s->accounts->active('Other', 'other@example.invalid');
        $saved = $api->update(
            $this->s->owner,
            $id,
            '1',
            AccountPatch::empty()->withBiography('Invented biography')->withWebsite('https://example.invalid/'),
        );
        self::assertSame('2', $saved->version);
        self::assertSame(
            '2',
            $api->update($this->s->owner, $id, '2', AccountPatch::empty()->withBiography('Invented biography'))->version,
        );
        $next = $api->update(
            $this->s->owner,
            $id,
            '2',
            AccountPatch::empty()->withDisplayName('Changed publisher')->withoutWebsite(),
        );
        $profile = $api->profile($this->s->owner, $id);
        self::assertNotNull($profile);
        self::assertSame('3', $next->version);
        self::assertSame('Invented biography', $profile->biography);
        self::assertNull($profile->website);
        try {
            $api->update($outsider, $id, '3', AccountPatch::empty()->withDisplayName('Must fail'));
            self::fail('Unauthorized publisher edit.');
        } catch (AuthorizationDenied $failure) {
            self::assertSame('resource.not_found', $failure->getMessage());
        }
        self::assertSame('Changed publisher', $api->profile($this->s->owner, $id)?->displayName);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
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

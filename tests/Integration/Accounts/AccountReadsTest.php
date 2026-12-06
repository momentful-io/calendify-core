<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AccountReadsTest extends TestCase
{
    private PublicationScenario $s;
    private ?string $directory = null;

    public function testCurrentContextProjectsOnlyOwnDisplayDefaultsWithoutProfileText(): void
    {
        $api = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock]);
        $before = $api->settings($this->s->owner);
        $preferences = new AccountPreferences('de', 'Europe/Berlin', 'dark');
        $saved = $api->update(
            $this->s->owner,
            $this->s->owner->id,
            $before->version,
            AccountPatch::empty()->withDisplayName('Invented display')->withProfileVisibility('private')
                ->withPreferences($preferences)->withBiography('Private invented biography')->withWebsite(
                    'https://example.invalid/private-profile',
                ),
        );
        $queries = new QueryRecording();
        $other = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $context = InjectedServices::make(Accounts::class, [$other, $this->s->accounts->clock])->context(
                $this->s->owner,
            );
            self::assertSame('Owner', $context->identity->username);
            self::assertTrue($context->identity->canCreatePublisher);
            self::assertSame($saved->version, $context->display->version);
            self::assertSame('Invented display', $context->display->displayName);
            self::assertEquals($preferences, $context->display->preferences);
            self::assertSame(['id', 'username', 'version', 'displayName', 'preferences', 'hasAvatar'],
                array_keys(get_object_vars($context->display)));
            self::assertStringNotContainsString('biography', json_encode($context, JSON_THROW_ON_ERROR));
            foreach ($queries->statements as $sql) {
                self::assertDoesNotMatchRegularExpression('/\b(?:biography|website|profile)\b/i', $sql);
            }
            self::assertCount(
                1,
                array_filter(
                    $queries->statements,
                    static fn(string $sql): bool => str_contains(
                        $sql,
                        'SELECT username,version,display_name,preferences,avatar_asset_id',
                    ),
                ),
            );
        } finally {
            $other->close();
        }
    }

    public function testContextRejectsBlockedAndNonhumanAccountsBeforeDisplayHydration(): void
    {
        $api = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock]);
        $actor = $this->s->owner;
        $this->s->connection->executeStatement(
            "UPDATE account SET state='blocked' WHERE id=?",
            [$this->s->accounts->internal($actor)],
        );
        try {
            $api->context($actor);
            self::fail('Blocked context');
        } catch (AuthenticationFailed $failure) {
            self::assertSame('authentication.no_longer_valid', $failure->getMessage());
        }
        $this->s->connection->executeStatement(
            "UPDATE account SET state='active',kind='integration' WHERE id=?",
            [$this->s->accounts->internal($actor)],
        );
        try {
            $api->context($actor);
            self::fail('Service identity has no owner display context');
        } catch (AuthenticationFailed|AuthorizationDenied $failure) {
            self::assertContains($failure->getMessage(), ['authentication.no_longer_valid', 'access.denied']);
        }
    }

    public function testAvatarWritesReturnOnlyAvatarStateAndNeverHydrateProfileText(): void
    {
        $this->directory = sys_get_temp_dir() . '/calendify-test-avatar-' . bin2hex(random_bytes(8));
        $storage = new LocalOriginalStorage($this->directory);
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media($storage);
        $asset = $media->upload(
            $this->s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented owner'),
        );
        $settings = InjectedServices::make(Accounts::class, [$this->s->connection, $this->s->accounts->clock])
            ->settings($this->s->owner);
        $queries = new QueryRecording();
        $other = SyntheticDatabase::connect(queryGate: $queries);
        try {
            $api = (new CoreServices($other, $this->s->accounts->clock))->media($storage);
            $state = $api->setAvatar(
                $this->s->owner,
                $this->s->owner->id,
                $settings->version,
                $asset->id,
                $asset->version,
            );
            self::assertSame(['id', 'version', 'hasAvatar'], array_keys(get_object_vars($state)));
            self::assertTrue($state->hasAvatar);
            self::assertNotSame($settings->version, $state->version);
            self::assertSame(
                $state->version,
                $api->setAvatar(
                    $this->s->owner,
                    $this->s->owner->id,
                    $state->version,
                    $asset->id,
                    $asset->version,
                )->version,
            );
            self::assertNotNull($api->avatarView($this->s->owner, $this->s->owner->id));
            self::assertNull($api->avatarView(null, $this->s->owner->id));
            foreach ($queries->statements as $sql) {
                self::assertDoesNotMatchRegularExpression('/\b(?:biography|website|profile)\b/i', $sql);
                self::assertDoesNotMatchRegularExpression('/\b(?:preferences|profile)\b/i', $sql);
            }
            $cleared = $api->setAvatar($this->s->owner, $this->s->owner->id, $state->version, null);
            self::assertFalse($cleared->hasAvatar);
            self::assertSame(SyntheticImages::png(), $api->original($this->s->owner, $asset->id)->content());
        } finally {
            $other->close();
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
        if (null !== $this->directory) {
            (new Filesystem())->remove($this->directory);
        }
    }
}

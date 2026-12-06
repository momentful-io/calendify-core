<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Calendify\Core\Tests\Fixtures\Shared\TransactionInterleaving;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class AccountProfilesTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testPrivatePublicAndRegisteredProfilesHaveIndependentCurrentAudiences(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $api = $factory->resources()->accounts;
        $owner = $this->scenario->owner;
        $reader = $this->scenario->accounts->active('ProfileReader', 'profile.reader@example.invalid');
        $this->scenario->event();
        self::assertNull($api->profile(null, $owner->id));
        self::assertNull($api->profile($reader, $owner->id));
        self::assertNull($api->profile($this->scenario->admin, $owner->id));
        $private = $api->profile($owner, $owner->id);
        self::assertNotNull($private);
        self::assertArrayNotHasKey('username', get_object_vars($private));
        self::assertSame('user', $private->kind);
        $settings = $api->settings($owner);
        $saved = $api->update(
            $owner,
            $owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Visible name')->withProfileVisibility('registered')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        self::assertNull($api->profile(null, $owner->id));
        self::assertSame('Visible name', $api->profile($reader, $owner->id)?->displayName);
        $api->update(
            $owner,
            $owner->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Public name')->withProfileVisibility('public')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        $public = $api->profile(null, $owner->id);
        self::assertNotNull($public);
        self::assertSame('Public name', $public->displayName);
        self::assertSame(['id', 'displayName', 'visibility', 'version', 'biography', 'website', 'hasAvatar', 'kind'],
            array_keys(get_object_vars($public)));
    }

    public function testValidIntegrationCredentialsDoNotCountAsRegisteredHumanProfileViewers(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $owner = $this->scenario->owner;
        $settings = $factory->resources()->accounts->settings($owner);
        $factory->resources()->accounts->update(
            $owner,
            $owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Registered name')->withProfileVisibility('registered')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        $service = $factory->serviceAccounts()->create($this->scenario->admin, 'ProfileWorker');
        $credential = $factory
            ->clientCredentials(86400)->issue(
                $this->scenario->admin,
                $service,
                RoleScope::publisher($this->scenario->publisher),
                ['publication.read'],
                new DateTimeImmutable('+1 hour'),
            );
        $actor = (new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->scenario->connection]),
            $this->scenario->accounts->limits))->authenticate(
                $credential->secret->reveal(),
                $this->scenario->accounts->address,
            )->actor;
        self::assertNull($factory->resources()->accounts->profile($actor, $owner->id));
    }

    public function testDeniedProfileDoesNotHydratePrivateNameOrProfilePayload(): void
    {
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        self::assertNull(
            (new CoreFactory($connection, $this->scenario->accounts->clock))->resources()->accounts->profile(
                null,
                $this->scenario->owner->id,
            ),
        );
        foreach ($recording->statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/\b(?:username|profile|password_hash|email)\b/i', $sql);
        }
        $connection->close();
    }

    public function testProfileReadSeesPrivacyChangeBeyondAnEarlierSchemaSnapshot(): void
    {
        $owner = $this->scenario->owner;
        $api = (new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock))->resources()->accounts;
        $settings = $api->settings($owner);
        $saved = $api->update(
            $owner,
            $owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Private after race')->withProfileVisibility('public')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        $this->scenario->connection->close();
        $result = TransactionInterleaving::afterSnapshot(
            static function () use ($owner, $saved): string {
                $connection = SyntheticDatabase::connect();
                (new CoreFactory($connection, new MockClock('2026-11-01T12:00:00Z')))->resources()->accounts->update(
                    $owner,
                    $owner->id,
                    $saved->version,
                    AccountPatch::empty()->withDisplayName('Private after race')->withProfileVisibility('private')
                        ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
                );
                $connection->close();

                return 'privacy_committed';
            },
            static function (InstallationQueryGate $gate) use ($owner): string {
                $connection = SyntheticDatabase::connect(queryGate: $gate);
                $profile = (new CoreFactory(
                    $connection, new MockClock('2026-11-01T12:00:00Z'),
                ))->resources()->accounts->profile(null, $owner->id);
                $connection->close();

                return null === $profile ? 'unavailable' : 'leaked';
            },
        );
        self::assertSame(['privacy_committed', 'unavailable'], $result);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ProfileAddressesTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testOneNamespaceFixedClaimsAndStableUuidSurviveDisplayNameChange(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $addresses = $factory->profileAddresses();
        $owner = $this->scenario->owner;
        $settings = $factory->resources()->accounts->settings($owner);
        $saved = $factory->resources()->accounts->update(
            $owner,
            $owner->id,
            $settings->version,
            AccountPatch::empty()->withDisplayName('Public owner')->withProfileVisibility('public')->withPreferences(
                new AccountPreferences(),
            )->withoutBiography()->withoutWebsite(),
        );
        $accounts = $factory->resources()->accounts;
        $claimed = $accounts->update(
            $owner,
            $owner->id,
            $saved->version,
            AccountPatch::empty()->withPublicSlug('Invented_Owner'),
        );
        $claim = $addresses->get(null, $owner->id);
        self::assertNotNull($claim);
        self::assertSame('invented_owner', $claim->slug);
        self::assertSame((string) $owner->id, (string) $addresses->resolve(null, 'INVENTED_OWNER')?->id);
        self::assertSame(
            $claimed->version,
            $accounts->update(
                $owner,
                $owner->id,
                $claimed->version,
                AccountPatch::empty()->withPublicSlug('invented_owner'),
            )->version,
        );
        $this->refused(
            fn() => $accounts->update(
                $owner,
                $this->scenario->publisher,
                '1',
                AccountPatch::empty()->withPublicSlug('Invented_Owner'),
            ),
            'profile.address_unavailable',
        );
        self::assertSame('1', $accounts->currentVersion($owner, $this->scenario->publisher)->version);
        $this->refused(
            fn() => $accounts->update(
                $owner,
                $owner->id,
                $claimed->version,
                AccountPatch::empty()->withPublicSlug('renamed_owner'),
            ),
            'profile.address_fixed',
        );
        $accounts->update(
            $owner,
            $owner->id,
            $claimed->version,
            AccountPatch::empty()->withDisplayName('Changed display name'),
        );
        $current = $addresses->resolve(null, 'invented_owner');
        self::assertSame((string) $owner->id, (string) $current?->id);
        self::assertSame('invented_owner', $current?->slug);
        self::assertEquals($claim, $current);
        self::assertSame(['id', 'slug'], array_keys(get_object_vars($claim)));
        $accounts->update(
            $owner,
            $this->scenario->publisher,
            '1',
            AccountPatch::empty()->withPublicSlug('InventedFestival'),
        );
        self::assertSame('inventedfestival', $addresses->get($owner, $this->scenario->publisher)?->slug);
        self::assertSame('2', $accounts->currentVersion($owner, $this->scenario->publisher)->version);
        self::assertSame(
            2,
            (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account WHERE public_slug IS NOT NULL'),
        );
    }

    private function refused(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Refused profile-address operation succeeded.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testCurrentProfileAudienceProtectsSlugAndUuidWithoutHydratingPrivateText(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $addresses = $factory->profileAddresses();
        $owner = $this->scenario->owner;
        $settings = $factory->resources()->accounts->settings($owner);
        $factory->resources()->accounts->update(
            $owner,
            $owner->id,
            $settings->version,
            AccountPatch::empty()->withPublicSlug('private_person'),
        );
        $factory->resources()->accounts->update(
            $owner,
            $this->scenario->publisher,
            '1',
            AccountPatch::empty()->withPublicSlug('private_publisher'),
        );
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        $reader = (new CoreFactory($connection, $this->scenario->accounts->clock))->profileAddresses();
        self::assertNull($reader->resolve(null, 'private_person'));
        self::assertNull($reader->resolve(null, 'private_publisher'));
        self::assertNull($reader->get(null, $owner->id));
        self::assertNull($reader->get(null, $this->scenario->publisher));
        self::assertNull($reader->resolve(null, 'unknown_person'));
        foreach ($recording->statements as $sql) {
            self::assertDoesNotMatchRegularExpression(
                '/\b(?:username|password_hash|email|profile|preferences|biography|website|display_name|name)\b/i',
                $sql,
            );
        }
        $connection->close();
        self::assertSame('private_person', $addresses->resolve($owner, 'private_person')?->slug);
        self::assertSame('private_publisher', $addresses->resolve($owner, 'private_publisher')?->slug);
    }

    public function testWrongHumanAndStaleVersionCannotClaimOrAdvanceState(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $accounts = $factory->resources()->accounts;
        $reader = $this->scenario->accounts->active('HandleReader', 'handle.reader@example.invalid');
        $this->refused(
            fn() => $accounts->update(
                $reader,
                $this->scenario->owner->id,
                '1',
                AccountPatch::empty()->withPublicSlug('foreign_user'),
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $accounts->update(
                $reader,
                $this->scenario->publisher,
                '1',
                AccountPatch::empty()->withPublicSlug('foreign_publisher'),
            ),
            'resource.not_found',
        );
        $this->refused(
            fn() => $accounts->update(
                $this->scenario->owner,
                $this->scenario->publisher,
                '0',
                AccountPatch::empty()->withPublicSlug('stale_publisher'),
            ),
            'write.precondition_failed',
        );
        self::assertSame(
            0,
            (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account WHERE public_slug IS NOT NULL'),
        );
        self::assertSame('1', $accounts->currentVersion($this->scenario->owner, $this->scenario->publisher)->version);
    }

    public function testLateProfileVersionFailureRollsBackClaimAndProfileVersion(): void
    {
        $accounts = (new CoreFactory(
            $this->scenario->connection, $this->scenario->accounts->clock,
        ))->resources()->accounts;
        $this->scenario->connection->executeStatement(
            "CREATE TRIGGER synthetic_fail_address_version BEFORE UPDATE ON account FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.injected_address_version_failure'",
        );
        try {
            $accounts->update(
                $this->scenario->owner,
                $this->scenario->publisher,
                '1',
                AccountPatch::empty()->withPublicSlug('rolled_back'),
            );
            self::fail('Failed profile-version write committed a profile address.');
        } catch (DriverException) {
            self::assertSame(
                0,
                (int) $this->scenario->connection->fetchOne(
                    'SELECT COUNT(*) FROM account WHERE public_slug IS NOT NULL',
                ),
            );
            self::assertSame(
                1,
                (int) $this->scenario->connection->fetchOne(
                    'SELECT version FROM account WHERE public_uuid=?',
                    [$this->scenario->publisher->bytes()],
                    [ParameterType::BINARY],
                ),
            );
        } finally {
            $this->scenario->connection->executeStatement('DROP TRIGGER synthetic_fail_address_version');
        }
    }

    public function testDeletingAnAccountRemovesItsAddressAndSurvivorRemainsUnique(): void
    {
        $factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $reader = $this->scenario->accounts->active('ErasedHandle', 'erased.handle@example.invalid');
        $accounts = $factory->resources()->accounts;
        $accounts->update(
            $reader,
            $reader->id,
            $accounts->settings($reader)->version,
            AccountPatch::empty()->withPublicSlug('erased_handle'),
        );
        $accounts->update(
            $this->scenario->owner,
            $this->scenario->publisher,
            '1',
            AccountPatch::empty()->withPublicSlug('surviving_publisher'),
        );
        // Fixture removes the empty self-scope before testing the embedded address's physical lifetime.
        $internal = $this->scenario->accounts->internal($reader);
        $this->scenario->connection->delete('ownership_scope', ['publisher_id' => $internal]);
        $this->scenario->connection->delete('account', ['id' => $internal]);
        $addresses = $factory->profileAddresses();
        self::assertNull($addresses->resolve(null, 'erased_handle'));
        self::assertSame(
            'surviving_publisher',
            $addresses->resolve($this->scenario->owner, 'surviving_publisher')?->slug,
        );
        try {
            $this->scenario->connection->executeStatement(
                'UPDATE account SET public_slug=? WHERE public_uuid=?',
                ['surviving_publisher', $this->scenario->owner->id->bytes()],
                [ParameterType::STRING, ParameterType::BINARY],
            );
            self::fail('Two accounts cannot have the same fixed address.');
        } catch (DriverException) {
            self::assertSame(
                1,
                (int) $this->scenario->connection->fetchOne(
                    'SELECT COUNT(*) FROM account WHERE public_slug IS NOT NULL',
                ),
            );
        }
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

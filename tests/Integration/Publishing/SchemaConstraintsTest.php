<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Publishing;

use Calendify\Core\Api\IdentityAccess\Dto\RegistrationInput;
use Calendify\Core\Api\Publishing\Value\Catalogue\CountryCode;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;

/** Current domain/schema protections retained independently of obsolete development-version upgrade paths. */
final class SchemaConstraintsTest extends TestCase
{
    private PublicationScenario $scenario;

    public function testHumanContactAndCanonicalKeyMustRemainPaired(): void
    {
        $this->expectException(DriverException::class);
        $this->scenario->connection->executeStatement(
            'UPDATE account SET email_key=NULL WHERE public_uuid=?',
            [$this->scenario->owner->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testUnrecognizedActionKindStillFailsTheDatabaseCheck(): void
    {
        $this->expectException(DriverException::class);
        $this->scenario->connection->executeStatement("UPDATE account_action SET kind='unbounded-bypass'");
    }

    public function testPersonalSelectionRemainsClosedToMarksAndCannotStoreFollows(): void
    {
        $connection = $this->scenario->connection;
        $event = $this->scenario->event();
        foreach (['like', 'agenda', 'share', 'ignore'] as $kind) {
            $connection->insert('personal_selection', [
                'account_id' => $this->scenario->accounts->internal($this->scenario->owner),
                'publication_id' => $this->scenario->internal($event->id),
                'target_key' => hash('sha256', 'synthetic publication target', true),
                'kind' => $kind,
                'created_at' => '2026-11-01 10:00:00',
            ], ['target_key' => ParameterType::BINARY]);
        }
        foreach (['follow', 'unbounded-bypass'] as $invalid) {
            try {
                $connection->executeStatement("UPDATE personal_selection SET kind=? WHERE kind='like'", [$invalid]);
                self::fail('A non-mark kind bypassed the closed database constraint.');
            } catch (DriverException) {
                self::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM personal_selection'));
                self::assertSame(
                    1,
                    (int) $connection->fetchOne("SELECT COUNT(*) FROM personal_selection WHERE kind='like'"),
                );
            }
        }
    }

    public function testPendingWorkFencesPhysicalCatalogRemoval(): void
    {
        $connection = $this->scenario->connection;
        $asset = $this->asset();
        $connection->insert(
            'media_privacy_work',
            [
                'asset_id' => $asset,
                'account_uuid' => Identity::create()->bytes(),
                'expected_sha256' => hash('sha256', 'invented schema original', true),
                'replacement_sha256' => hash('sha256', 'invented replacement', true),
                'mime_type' => 'image/png',
                'byte_size' => 24,
                'width' => 2,
                'height' => 3,
            ],
            [
                'account_uuid' => ParameterType::BINARY,
                'expected_sha256' => ParameterType::BINARY,
                'replacement_sha256' => ParameterType::BINARY,
            ],
        );
        $this->expectException(DriverException::class);
        $connection->executeStatement('DELETE FROM media_asset WHERE id=?', [$asset]);
    }

    private function asset(): string
    {
        $connection = $this->scenario->connection;
        $connection->insert('media_asset', [
            'public_uuid' => Identity::create()->bytes(),
            'uploaded_by' => $this->scenario->accounts->internal($this->scenario->owner),
            'sha256' => hash('sha256', 'invented schema original', true),
            'storage_key' => bin2hex(random_bytes(32)),
            'mime_type' => 'image/png',
            'byte_size' => 32,
            'width' => 2,
            'height' => 3,
            'provenance' => '{"schema":"urn:calendify:payload:media-provenance:1","data":{"sourceKind":"synthetic"}}',
            'rights' => '{"schema":"urn:calendify:payload:media-rights:1","data":{"status":"unreviewed"}}',
        ], ['public_uuid' => ParameterType::BINARY, 'sha256' => ParameterType::BINARY]);

        return (string) $connection->lastInsertId();
    }

    public function testPrivacyStateRequiresItsPersistentPrivacyMarker(): void
    {
        $asset = $this->asset();
        $this->expectException(DriverException::class);
        $this->scenario->connection->executeStatement("UPDATE media_asset SET state='privacy' WHERE id=?", [$asset]);
    }

    public function testRemovingOneUsePreservesOriginalAndOtherUses(): void
    {
        $connection = $this->scenario->connection;
        $first = $this->scenario->event('first-media-event');
        $second = $this->scenario->calendar('second-media-calendar');
        $asset = $this->asset();
        foreach ([$first, $second] as $publication) {
            $connection->insert('media_use', [
                'public_uuid' => Identity::create()->bytes(),
                'publication_id' => $this->scenario->internal($publication->id),
                'asset_id' => $asset,
                'slot_key' => 'cover',
                'locale' => 'en',
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $connection->executeStatement(
            'DELETE FROM media_use WHERE publication_id=?',
            [$this->scenario->internal($first->id)],
        );
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM media_use WHERE asset_id=?', [$asset]));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM media_asset WHERE id=?', [$asset]));
    }

    public function testExpiredPendingReservationWithAvatarReferenceIsNotReclaimed(): void
    {
        $connection = $this->scenario->connection;
        $accounts = $this->scenario->accounts;
        $input = new RegistrationInput('PendingAvatar', 'pending.avatar@example.invalid', TestAccounts::PASSWORD);
        $accounts->registration->request($input, $accounts->address);
        $pending = (string) $connection->fetchOne("SELECT id FROM account WHERE username='PendingAvatar'");
        $asset = $this->asset();
        $connection->executeStatement(
            'UPDATE account SET avatar_asset_id=?,pending_until=? WHERE id=?',
            [
                $asset,
                $accounts->clock
                    ->now()->modify('-1 hour')->format('Y-m-d H:i:s.u'),
                $pending,
            ],
        );
        $messages = count($accounts->mail->messages);
        $accounts->registration->request($input, $accounts->address);
        self::assertSame(
            $pending,
            (string) $connection->fetchOne("SELECT id FROM account WHERE username='PendingAvatar'"),
        );
        self::assertCount($messages, $accounts->mail->messages);
        self::assertSame(
            $asset,
            (string) $connection->fetchOne('SELECT avatar_asset_id FROM account WHERE id=?', [$pending]),
        );
    }

    public function testLocationReadKeysFollowAuthoredAddressAndRejectIndependentCityWrites(): void
    {
        $connection = $this->scenario->connection;
        $place = new LocationDetails(
            'Invented hall', postalCode: 'sw1a 1aa', city: 'London', country: new CountryCode(
                'GB',
            ),
        );
        $publisher = $connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->scenario->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $connection->insert('location', [
            'public_uuid' => Identity::create()->bytes(),
            'publisher_id' => $publisher,
            'label' => $place->label,
            'address' => $place->address(),
            'country_code' => $place->country?->value,
        ], ['public_uuid' => ParameterType::BINARY]);
        $id = $connection->lastInsertId();
        self::assertSame(['city' => 'London', 'postal_code_key_v1' => 'SW1A1AA'],
            $connection->fetchAssociative('SELECT city,postal_code_key_v1 FROM location WHERE id=?', [$id]));
        $connection->executeStatement(
            "UPDATE location SET address=JSON_SET(address,'$.data.city','Corrected city') WHERE id=?",
            [$id],
        );
        self::assertSame('Corrected city', $connection->fetchOne('SELECT city FROM location WHERE id=?', [$id]));
        $this->expectException(DriverException::class);
        $connection->executeStatement("UPDATE location SET city='Independent duplicate' WHERE id=?", [$id]);
    }

    protected function setUp(): void
    {
        $this->scenario = new PublicationScenario();
    }

    protected function tearDown(): void
    {
        $this->scenario->connection->close();
    }
}

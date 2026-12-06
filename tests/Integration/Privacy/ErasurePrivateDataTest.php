<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Authentication\SessionWorkflow;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasurePrivateData;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ErasurePrivateDataTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;
    private ?string $mediaDirectory = null;

    public function testStageCannotRunOutsideTheCoordinatorsTransaction(): void
    {
        $this->expectExceptionMessage('erasure.transaction_required');
        InjectedServices::make(
            ErasurePrivateData::class,
            [$this->scenario->connection, $this->scenario->accounts->clock],
        )->remove($this->scenario->owner->id);
    }

    public function testActiveAccountCannotBeDeletedByTheInternalPayloadStage(): void
    {
        $connection = $this->scenario->connection;
        $connection->beginTransaction();
        $this->expectExceptionMessage('erasure.confirmed_disabled_account_required');
        InjectedServices::make(ErasurePrivateData::class, [$connection, $this->scenario->accounts->clock])->remove(
            $this->scenario->owner->id,
        );
    }

    public function testLastAdministratorCannotBeLostThroughAccountErasure(): void
    {
        $this->beginErasing($this->scenario->admin);
        $this->expectExceptionMessage('roles.last_administrator');
        InjectedServices::make(
            ErasurePrivateData::class,
            [$this->scenario->connection, $this->scenario->accounts->clock],
        )->remove($this->scenario->admin->id);
    }

    private function beginErasing(AuthenticatedAccount $actor): void
    {
        $this->scenario->connection->beginTransaction();
        // This fixture has no content under any human self identity; its empty self scope has already retired in the preceding resource stage.
        $this->scenario->connection->executeStatement(
            'DELETE FROM ownership_scope WHERE publisher_id=?',
            [$this->scenario->accounts->internal($actor)],
        );
        $this->scenario->connection->executeStatement(
            "UPDATE account SET state='erasing',security_version=security_version+1 WHERE public_uuid=?",
            [$actor->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testGenuineOwnershipMustBeReconciledBeforePayloadRemoval(): void
    {
        $this->beginErasing($this->scenario->owner);
        $this->expectExceptionMessage('erasure.resource_reconciliation_required');
        InjectedServices::make(
            ErasurePrivateData::class,
            [$this->scenario->connection, $this->scenario->accounts->clock],
        )->remove($this->scenario->owner->id);
    }

    public function testUnmappedHistoricalPublisherCannotBeSilentlyOrphaned(): void
    {
        $connection = $this->scenario->connection;
        $connection->executeStatement('DELETE FROM ownership_scope WHERE publisher_id IS NOT NULL');
        $this->beginErasing($this->scenario->owner);
        $this->expectExceptionMessage('erasure.resource_reconciliation_required');
        InjectedServices::make(ErasurePrivateData::class, [$connection, $this->scenario->accounts->clock])->remove(
            $this->scenario->owner->id,
        );
    }

    public function testPrivateSqlPayloadsAreRemovedWithoutChangingAnotherAccountsState(): void
    {
        $scenario = $this->scenario;
        $actor = $scenario->accounts->active('Erasable', 'erasable@example.invalid');
        $internal = $scenario->accounts->internal($actor);
        $connection = $scenario->connection;
        $calendar = $scenario->calendar();
        $this->factory->personalMarks()->set($actor, $calendar->id, 'follow', true);
        InjectedServices::make(SessionWorkflow::class, [$connection])->begin($actor);
        $uuid = Identity::create();
        $connection->insert(
            'social_identity',
            [
                'public_uuid' => Identity::create()->bytes(),
                'account_id' => $internal,
                'provider_key' => 'github',
                'subject' => 'invented-stable-subject',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $connection->insert(
            'provider_request',
            [
                'public_uuid' => Identity::create()->bytes(),
                'account_id' => $internal,
                'state' => 'pending',
                'reason' => 'Private applicant sentinel',
                'created_at' => '2026-11-01 00:00:00',
            ],
            ['public_uuid' => ParameterType::BINARY],
        );
        $connection->insert(
            'api_client_credential',
            [
                'public_uuid' => $uuid->bytes(),
                'account_id' => $internal,
                'publication_id' => $scenario->internal($calendar->id),
                'token_hash' => str_repeat('x', 32),
                'security_version' => $actor->securityVersion,
                'created_at' => '2026-11-01 00:00:00',
                'expires_at' => '2026-11-02 00:00:00',
            ],
            ['public_uuid' => ParameterType::BINARY, 'token_hash' => ParameterType::BINARY],
        );
        $connection->insert('provider_request', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $scenario->accounts->internal($scenario->owner),
            'state' => 'pending',
            'reason' => 'Other applicant reason sentinel',
            'created_at' => '2026-11-01 00:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $otherCount = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM account_action WHERE account_id=?',
            [$scenario->accounts->internal($scenario->owner)],
        );
        $this->beginErasing($actor);
        self::assertTrue(
            InjectedServices::make(ErasurePrivateData::class, [$connection, $this->scenario->accounts->clock])->remove(
                $actor->id,
            ),
        );
        $connection->commit();
        self::assertFalse($connection->fetchOne('SELECT id FROM account WHERE id=?', [$internal]));
        foreach (
            [
                'account_action',
                'api_client_credential',
                'social_identity',
                'provider_request',
                'collection_subscription',
                'role_assignment',
            ] as $table
        ) {
            self::assertSame(
                0,
                (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE account_id=?', [$internal]),
            );
        }
        self::assertSame(
            'Other applicant reason sentinel',
            $connection->fetchOne(
                'SELECT reason FROM provider_request WHERE account_id=?',
                [$scenario->accounts->internal($scenario->owner)],
            ),
        );
        self::assertSame(
            $otherCount,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM account_action WHERE account_id=?',
                [$scenario->accounts->internal($scenario->owner)],
            ),
        );
        self::assertNotNull($this->factory->resources()->find($scenario->owner, $calendar->id));
        $connection->beginTransaction();
        self::assertFalse(
            InjectedServices::make(ErasurePrivateData::class, [$connection, $this->scenario->accounts->clock])->remove(
                $actor->id,
            ),
        );
        $connection->commit();
    }

    public function testConsentedTransferredPublisherAndItsContentSurviveHistoricalCreatorRemoval(): void
    {
        $scenario = $this->scenario;
        $event = $scenario->event();
        $bob = $scenario->accounts->active('Bob', 'bob@example.invalid');
        $ownership = $this->factory->ownership();
        $target = new OwnershipTarget('publisher', $scenario->publisher);
        $state = $ownership->state($scenario->owner, $target);
        $offer = $ownership->propose(
            $scenario->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
        );
        $ownership->accept($bob, $offer->id, $offer->version);
        $this->beginErasing($scenario->owner);
        self::assertTrue(
            InjectedServices::make(ErasurePrivateData::class, [$scenario->connection, $this->scenario->accounts->clock])
                ->remove($scenario->owner->id),
        );
        $scenario->connection->commit();
        self::assertNull(
            $scenario->connection->fetchOne(
                'SELECT created_by FROM account WHERE public_uuid=?',
                [$scenario->publisher->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            $event->id->bytes(),
            $scenario->connection->fetchOne(
                'SELECT public_uuid FROM publication WHERE id=?',
                [$scenario->internal($event->id)],
            ),
        );
        $bob = $scenario->accounts->login->password('Bob', TestAccounts::PASSWORD, $scenario->accounts->address);
        self::assertEquals([$bob->id], $ownership->state($bob, $target)->owners);
    }

    public function testSqlRollbackRestoresRemovedAccountActionsAndPrivateApplicationPayload(): void
    {
        $scenario = $this->scenario;
        $actor = $scenario->accounts->active('Rollback', 'rollback@example.invalid');
        $internal = $scenario->accounts->internal($actor);
        $scenario->connection->insert('provider_request', [
            'public_uuid' => Identity::create()->bytes(),
            'account_id' => $internal,
            'state' => 'pending',
            'reason' => 'Private rollback sentinel',
            'created_at' => '2026-11-01 00:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $before = (int) $scenario->connection->fetchOne(
            'SELECT COUNT(*) FROM account_action WHERE account_id=?',
            [$internal],
        );
        $this->beginErasing($actor);
        self::assertTrue(
            InjectedServices::make(ErasurePrivateData::class, [$scenario->connection, $this->scenario->accounts->clock])
                ->remove($actor->id),
        );
        $scenario->connection->rollBack();
        self::assertSame(
            'active',
            $scenario->connection->fetchOne('SELECT state FROM account WHERE id=?', [$internal]),
        );
        self::assertSame(
            $before,
            (int) $scenario->connection->fetchOne('SELECT COUNT(*) FROM account_action WHERE account_id=?', [$internal]),
        );
        self::assertSame(
            'Private rollback sentinel',
            $scenario->connection->fetchOne('SELECT reason FROM provider_request WHERE account_id=?', [$internal]),
        );
    }

    public function testIndependentOriginalConfirmerIsMinimizedWithoutChangingRemainingCustodyRightsOrOriginal(): void
    {
        $scenario = $this->scenario;
        $this->mediaDirectory = sys_get_temp_dir() . '/calendify-private-erasure-' . bin2hex(random_bytes(8));
        $media = $this->factory->media(new LocalOriginalStorage($this->mediaDirectory));
        $asset = $media->upload(
            $scenario->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration(),
            $scenario->publisher,
        );
        $editor = $scenario->editor('Confirmer', ['media.manage']);
        $updated = $media->update(
            $editor,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(
                new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Holder', 'Necessary usage terms'),
            ),
        );
        $before = $media->original($scenario->owner, $asset->id)->content();
        $this->beginErasing($editor);
        self::assertTrue(
            InjectedServices::make(ErasurePrivateData::class, [$scenario->connection, $this->scenario->accounts->clock])
                ->remove($editor->id),
        );
        $scenario->connection->commit();
        self::assertFalse(
            $scenario->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$editor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $after = $media->asset($scenario->owner, $asset->id);
        self::assertEquals($updated->rights, $after->rights);
        self::assertSame($before, $media->original($scenario->owner, $asset->id)->content());
        $rights = (string) $scenario->connection->fetchOne(
            'SELECT rights FROM media_asset WHERE public_uuid=?',
            [$asset->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertStringNotContainsString((string) $editor->id, $rights);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            if ($this->scenario->connection->isTransactionActive()) {
                $this->scenario->connection->rollBack();
            }
            $this->scenario->connection->close();
        }
        if (null !== $this->mediaDirectory) {
            (new Filesystem())->remove($this->mediaDirectory);
        }
    }
}

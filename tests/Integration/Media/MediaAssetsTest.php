<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Administration\RoleAssignments;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\ControlledOriginalStorage;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;
use Throwable;

final class MediaAssetsTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;
    private MediaApiInterface $media;
    private ControlledOriginalStorage $storage;
    private string $directory;
    private RightsDeclaration $rights;
    private RecordingOperationLogger $logs;

    /** @return iterable<string,array{string,string,bool}> */
    public static function unsupportedDeletionReferences(): iterable
    {
        yield 'original cascade' => ['media_asset', 'CASCADE', false];
        yield 'original restrictive' => ['media_asset', 'RESTRICT', false];
        yield 'localized text cascade' => ['media_text', 'CASCADE', false];
        yield 'ownership cascade' => ['ownership_scope', 'CASCADE', false];
        yield 'interrupted original retry' => ['media_asset', 'CASCADE', true];
    }

    public function testOrdinaryHumanHasPrivateOriginalsWithoutProviderAndRetriesDoNotDuplicate(): void
    {
        $alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $request = Identity::create();
        $bytes = SyntheticImages::png();
        $asset = $this->media->upload($alice, $request, $bytes, $this->rights);
        self::assertSame('ready', $asset->state);
        self::assertSame([80, 40, 'image/png'], [$asset->width, $asset->height, $asset->mime]);
        self::assertSame($bytes, $this->media->original($alice, $asset->id)->content());
        self::assertSame('application/octet-stream', $this->media->original($alice, $asset->id)->mime);
        self::assertEquals($asset, $this->media->upload($alice, $request, $bytes, $this->rights));
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM media_asset'));
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
        self::assertSame(['id', 'version', 'state', 'mime', 'byteSize', 'width', 'height', 'rights'],
            array_keys(get_object_vars($asset)));
        $other = SyntheticDatabase::connect();
        $fresh = (new CoreFactory($other, $this->scenario->accounts->clock))
            ->media($this->storage)->asset($alice, $asset->id);
        self::assertEquals($asset, $fresh);
        $other->close();
        $this->denied(fn() => $this->media->upload($alice, $request, $bytes . 'different bytes', $this->rights),
            'media.identity_conflict');
    }

    private function denied(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected current Core refusal.');
        } catch (DomainException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testItemEditorCanUsePersonalImagesWithoutPublisherMediaAuthority(): void
    {
        $s = $this->scenario;
        $event = $s->event();
        $editor = $s->accounts->active('ImageEditor', 'image-editor@example.invalid');
        $role = $s->accounts->role(['event.manage', 'media.manage']);
        $roleId = Identity::fromBytes(
            (string) $s->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $roles = InjectedServices::make(RoleAssignments::class, [$s->connection, $s->accounts->clock]);
        $roles->assign(
            $s->admin,
            $editor->id,
            $roleId,
            TestAccounts::roleVersionFor($s->connection, $roleId),
            RoleScope::publication($event->id),
        );
        $editor = $s->accounts->login->password('ImageEditor', TestAccounts::PASSWORD, $s->accounts->address);
        $workspace = $this->factory->editorialWorkspace();
        self::assertFalse($workspace->item($editor, $event->id)->canUploadPublisherMedia);
        self::assertTrue($workspace->item($s->owner, $event->id)->canUploadPublisherMedia);
        $this->denied(
            fn() => $this->media->upload(
                $editor,
                Identity::create(),
                SyntheticImages::png(),
                $this->rights,
                $s->publisher,
            ),
            'access.denied',
        );
        $asset = $this->media->upload($editor, Identity::create(), SyntheticImages::png(), $this->rights);
        $placed = $this->media->place(
            $editor,
            $event->id,
            $s->version($event->id),
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Editor image')),
        );
        self::assertNotNull($this->media->rendition(null, $event->id, 'cover'));
        $this->media->removeUse($s->owner, $event->id, $placed->version, 'cover', 'en');
        self::assertNull($this->media->rendition(null, $event->id, 'cover'));
        self::assertSame(SyntheticImages::png(), $this->media->original($editor, $asset->id)->content());

        $grant = $roles->assign(
            $s->admin,
            $editor->id,
            $roleId,
            TestAccounts::roleVersionFor($s->connection, $roleId),
            RoleScope::publisher($s->publisher),
        );
        $editor = $s->accounts->login->password('ImageEditor', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($workspace->item($editor, $event->id)->canUploadPublisherMedia);
        self::assertSame(
            'ready',
            $this->media->upload(
                $editor,
                Identity::create(),
                SyntheticImages::png(),
                $this->rights,
                $s->publisher,
            )->state,
        );
        $roles->revoke($s->admin, $grant);
        $editor = $s->accounts->login->password('ImageEditor', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($workspace->item($editor, $event->id)->canUploadPublisherMedia);
        $this->denied(
            fn() => $this->media->upload(
                $editor,
                Identity::create(),
                SyntheticImages::png(),
                $this->rights,
                $s->publisher,
            ),
            'access.denied',
        );
    }

    public function testOtherOwnerAndAdministratorCannotReadPrivatePayloadOrOriginal(): void
    {
        $alice = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $bob = $this->scenario->accounts->active('Bob', 'bob@example.invalid');
        $asset = $this->media->upload($alice, Identity::create(), SyntheticImages::png(), $this->rights);
        foreach ([$bob, $this->scenario->admin] as $other) {
            $before = $this->storage->reads;
            $this->denied(fn() => $this->media->original($other, $asset->id), 'resource.not_found');
            self::assertSame($before, $this->storage->reads);
            $this->denied(
                fn() => $this->media->update(
                    $other,
                    $asset->id,
                    $asset->version,
                    MediaPatch::empty()->withRights(new RightsDeclaration()),
                ),
                'resource.not_found',
            );
        }
        self::assertSame([], $this->media->assets($bob)->items);
        self::assertEquals($this->rights, $this->media->asset($alice, $asset->id)->rights);
    }

    public function testInterruptedFileWriteStaysTrackedPrivateAndResumesTheSameOriginal(): void
    {
        $owner = $this->scenario->owner;
        $request = Identity::create();
        $bytes = SyntheticImages::png();
        $this->storage->interruptNextPut = true;
        try {
            $this->media->upload($owner, $request, $bytes, $this->rights);
            self::fail('Interrupted file write was reported ready.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.upload_pending', $failure->getMessage());
        }
        $pending = $this->media->assets($owner)->items;
        self::assertCount(1, $pending);
        self::assertSame('preparing', $pending[0]->state);
        $this->denied(fn() => $this->media->original($owner, $pending[0]->id), 'media.original_not_ready');
        $resumed = $this->media->upload($owner, $request, $bytes, $this->rights);
        self::assertSame((string) $pending[0]->id, (string) $resumed->id);
        self::assertSame('ready', $resumed->state);
        self::assertSame($bytes, $this->media->original($owner, $resumed->id)->content());
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    public function testRightsAndLocalizedDefaultsPreserveEmptyNullAndInvalidateUsesWithoutEditingTime(): void
    {
        $owner = $this->scenario->owner;
        $first = $this->scenario->event();
        $second = $this->scenario->calendar();
        $asset = $this->media->upload(
            $owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $this->scenario->publisher,
        );
        foreach ([$first, $second] as $publication) {
            // Seed only the references under test here; supported placement operations are tested separately.
            $this->scenario->connection->insert('media_use', [
                'public_uuid' => Identity::create()->bytes(),
                'publication_id' => $this->scenario->internal($publication->id),
                'asset_id' => $this->internal($asset->id),
                'slot_key' => 'cover',
                'locale' => 'en',
            ], ['public_uuid' => ParameterType::BINARY]);
        }
        $timeVersion = $this->scenario->connection->fetchOne('SELECT version FROM time_rule LIMIT 1');
        $localized = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('de-DE', '', null, 'Invented credit')),
        );
        self::assertEquals(
            new MediaText('de-de', '', null, 'Invented credit'),
            $this->media->defaultText($owner, $asset->id, 'de-DE'),
        );
        $restricted = new RightsDeclaration(
            'restricted',
            $this->rights->license,
            $this->rights->rightsHolder,
            'Private restriction',
        );
        $changed = $this->media->update(
            $owner,
            $asset->id,
            $localized->version,
            MediaPatch::empty()->withRights($restricted),
        );
        self::assertSame(
            $changed->version,
            $this->media->update(
                $owner,
                $asset->id,
                $changed->version,
                MediaPatch::empty()->withRights($restricted),
            )->version,
        );
        self::assertSame('3', $this->scenario->version($first->id));
        self::assertSame('3', $this->scenario->version($second->id));
        self::assertSame($timeVersion, $this->scenario->connection->fetchOne('SELECT version FROM time_rule LIMIT 1'));
        $this->denied(
            fn() => $this->media->update(
                $owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withText(new MediaText('en', 'Stale')),
            ),
            'write.precondition_failed',
        );
    }

    private function internal(Identity $asset): string
    {
        return (string) $this->scenario->connection->fetchOne(
            'SELECT id FROM media_asset WHERE public_uuid=?',
            [$asset->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testQuotaAndLocaleLimitsDoNotCreateUntrackedFilesOrPartialMetadata(): void
    {
        $owner = $this->scenario->owner;
        $media = $this->factory->media($this->storage, new MediaPolicy(maxAssetsPerAccount: 1, maxTextLocales: 1));
        $asset = $media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $first = $media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('en', 'One')),
        );
        $this->denied(
            fn() => $media->update(
                $owner,
                $asset->id,
                $first->version,
                MediaPatch::empty()->withText(new MediaText('de', 'Two')),
            ),
            'media.locale_limit',
        );
        $this->denied(fn() => $media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights),
            'media.asset_limit');
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
        self::assertSame('One', $media->defaultText($owner, $asset->id, 'en')->alt);
    }

    public function testUnknownRightsStayUnchangedAndOriginalIntegrityIsVerified(): void
    {
        $owner = $this->scenario->owner;
        $bytes = SyntheticImages::png();
        $asset = $this->media->upload($owner, Identity::create(), $bytes, $this->rights);
        $unknown = '{"schema":"urn:calendify:payload:media-rights:99","data":{"status":"cleared","private":"invented future state"}}';
        $this->scenario->connection->executeStatement(
            'UPDATE media_asset SET rights=? WHERE id=?',
            [$unknown, $this->internal($asset->id)],
        );
        $stored = $this->scenario->connection->fetchOne(
            'SELECT rights FROM media_asset WHERE id=?',
            [$this->internal($asset->id)],
        );
        $this->denied(
            fn() => $this->media->update(
                $owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withRights($this->rights),
            ),
            'media.unsupported_payload',
        );
        self::assertSame(
            $stored,
            $this->scenario->connection->fetchOne(
                'SELECT rights FROM media_asset WHERE id=?',
                [$this->internal($asset->id)],
            ),
        );
        self::assertSame($bytes, $this->media->original($owner, $asset->id)->content());
        $key = (string) $this->scenario->connection->fetchOne(
            'SELECT storage_key FROM media_asset WHERE id=?',
            [$this->internal($asset->id)],
        );
        file_put_contents($this->directory . '/' . $key, 'Invented corruption');
        $this->expectExceptionMessage('media.original_integrity_failed');
        $this->media->original($owner, $asset->id);
    }

    public function testRealPublisherScopedServiceCanManagePublisherMediaButHasNoPersonalLibrary(): void
    {
        $accounts = $this->scenario->accounts;
        $service = $this->factory->serviceAccounts()->create($this->scenario->admin, 'ImageWorker');
        $role = $accounts->role(['media.manage']);
        $uuid = Identity::fromBytes(
            (string) $this->scenario->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $scope = RoleScope::publisher($this->scenario->publisher);
        $this->factory
            ->roleAssignments()->assign(
                $this->scenario->admin,
                $service,
                $uuid,
                TestAccounts::roleVersionFor($this->scenario->connection, $uuid),
                $scope,
            );
        $credential = $this->factory
            ->clientCredentials(86400)->issue(
                $this->scenario->admin,
                $service,
                $scope,
                ['media.manage'],
                new DateTimeImmutable('+1 hour'),
            );
        $actor = (new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->scenario->connection]),
            $accounts->limits))->authenticate($credential->secret->reveal(), $accounts->address)->actor;
        $asset = $this->media->upload(
            $actor,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $this->scenario->publisher,
        );
        self::assertSame('ready', $asset->state);
        $this->denied(fn() => $this->media->assets($actor), 'access.denied');
        self::assertCount(1, $this->media->assets($actor, $this->scenario->publisher)->items);
    }

    #[DataProvider('unsupportedDeletionReferences')]
    public function testUnsupportedReferencesRefuseDeletionBeforeOriginalRemoval(
        string $table,
        string $rule,
        bool $retry,
    ): void {
        $owner = $this->scenario->owner;
        $bytes = SyntheticImages::png();
        $asset = $this->media->upload($owner, Identity::create(), $bytes, $this->rights);
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('en', 'Invented alt')),
        );
        $expectedVersion = $asset->version;
        if ($retry) {
            $this->storage->interruptNextRemove = true;
            try {
                $this->media->delete($owner, $asset->id, $expectedVersion);
                self::fail('Expected interrupted physical removal.');
            } catch (RuntimeException $failure) {
                self::assertSame('media.delete_pending', $failure->getMessage());
            }
        }
        $expectedVersion = $this->media->asset($owner, $asset->id)->version;
        $internal = $this->internal($asset->id);
        $reference = 'ownership_scope' === $table ? $this->scenario->connection->fetchOne(
            'SELECT id FROM ownership_scope WHERE media_asset_id=?',
            [$internal],
        ) : $internal;
        $column = 'media_text' === $table ? 'asset_id' : 'id';
        $locale = 'media_text' === $table
            ? ',locale VARCHAR(35) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL' : '';
        $localeKey = 'media_text' === $table ? ',locale' : '';
        $this->scenario->connection->executeStatement(
            'CREATE TABLE invented_media_dependent (reference_id BIGINT UNSIGNED NOT NULL' . $locale
            . ', note VARCHAR(32) NOT NULL, FOREIGN KEY (reference_id' . $localeKey . ') REFERENCES ' . $table . '('
            . $column . $localeKey . ') ON DELETE ' . $rule . ') ENGINE=InnoDB',
        );
        $fields = ['reference_id' => $reference, 'note' => 'Invented dependent'];
        if ('media_text' === $table) {
            $fields['locale'] = 'en';
        }
        $this->scenario->connection->insert('invented_media_dependent', $fields);
        $removals = $this->storage->removals;
        try {
            $failure = null;
            try {
                $this->media->delete($owner, $asset->id, $expectedVersion);
            } catch (Throwable $caught) {
                $failure = $caught->getMessage();
            }
            self::assertSame(
                $removals,
                $this->storage->removals,
                'Unsupported references must be refused before original I/O.',
            );
            self::assertSame('media.references_require_resolution', $failure);
            self::assertSame(
                1,
                (int) $this->scenario->connection->fetchOne(
                    'SELECT COUNT(*) FROM invented_media_dependent WHERE reference_id=?',
                    [$reference],
                ),
            );
            self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
            $current = $this->media->asset($owner, $asset->id);
            self::assertSame($retry ? 'deleting' : 'ready', $current->state);
            self::assertSame($retry ? (string) ((int) $asset->version + 1) : $asset->version, $current->version);
            self::assertCount(
                0,
                array_filter($this->logs->events(), static fn(array $event): bool => 'media.delete' === $event['event']),
            );
        } finally {
            $this->scenario->connection->executeStatement('DROP TABLE invented_media_dependent');
        }
        $this->media->delete($owner, $asset->id, $expectedVersion);
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM media_asset'));
    }

    public function testPendingOriginalErasureWorkBlocksOrdinaryDeletionBeforeFileAccess(): void
    {
        $owner = $this->scenario->owner;
        $bytes = SyntheticImages::png();
        $asset = $this->media->upload($owner, Identity::create(), $bytes, $this->rights);
        $internal = $this->internal($asset->id);
        $this->scenario->connection->insert(
            'media_privacy_work',
            [
                'asset_id' => $internal,
                'account_uuid' => $owner->id->bytes(),
                'expected_sha256' => hash('sha256', $bytes, true),
                'replacement_sha256' => str_repeat('r', 32),
                'mime_type' => $asset->mime,
                'byte_size' => $asset->byteSize,
                'width' => $asset->width,
                'height' => $asset->height,
            ],
            [
                'account_uuid' => ParameterType::BINARY,
                'expected_sha256' => ParameterType::BINARY,
                'replacement_sha256' => ParameterType::BINARY,
            ],
        );
        $this->denied(fn() => $this->media->delete($owner, $asset->id, $asset->version), 'media.in_use');
        self::assertSame(0, $this->storage->removals);
        self::assertSame($bytes, $this->media->original($owner, $asset->id)->content());
        self::assertSame($asset->version, $this->media->asset($owner, $asset->id)->version);
        self::assertSame(1, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM media_privacy_work'));
        self::assertCount(
            0,
            array_filter(
                $this->logs->events(),
                static fn(array $event): bool => 'media.delete_prepare' === $event['event'],
            ),
        );
        $this->scenario->connection->delete('media_privacy_work', ['asset_id' => $internal]);
        $this->media->delete($owner, $asset->id, $asset->version);
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    public function testInterruptedDeletionRetainsCustodyAndCompletesOnlyAfterPhysicalRemoval(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $this->storage->interruptNextRemove = true;
        try {
            $this->media->delete($owner, $asset->id, $asset->version);
            self::fail('Interrupted removal reported completed.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.delete_pending', $failure->getMessage());
        }
        $pending = $this->media->asset($owner, $asset->id);
        self::assertSame('deleting', $pending->state);
        self::assertNotSame($asset->version, $pending->version);
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
        $this->denied(fn() => $this->media->original($owner, $asset->id), 'media.original_not_ready');
        $this->denied(fn() => $this->media->delete($owner, $asset->id, $asset->version), 'write.precondition_failed');
        $this->media->delete($owner, $asset->id, $pending->version);
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM media_asset'));
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
        $this->denied(fn() => $this->media->delete($owner, $asset->id, $pending->version), 'resource.not_found');
        $this->denied(fn() => $this->media->delete($owner, $asset->id, '999'), 'resource.not_found');
    }

    public function testPreparingOriginalCanBeErasedWithoutReadingItsBytesAndThenReportsAbsent(): void
    {
        $owner = $this->scenario->owner;
        $upload = Identity::create();
        $this->storage->interruptNextPut = true;
        try {
            $this->media->upload($owner, $upload, SyntheticImages::png(), $this->rights);
            self::fail('Expected interrupted upload.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.upload_pending', $failure->getMessage());
        }
        $asset = $this->media->assets($owner)->items[0];
        $this->media->delete($owner, $asset->id, $asset->version);
        $this->denied(fn() => $this->media->asset($owner, $asset->id), 'resource.not_found');
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
        self::assertSame(0, $this->storage->reads);
    }

    public function testReferencedAssetRefusesDeletionBeforeAnyFileEffect(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload(
            $owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $this->scenario->publisher,
        );
        $publication = $this->scenario->event();
        $this->scenario->connection->insert('media_use', [
            'public_uuid' => Identity::create()->bytes(),
            'publication_id' => $this->scenario->internal($publication->id),
            'asset_id' => $this->internal($asset->id),
            'slot_key' => 'cover',
            'locale' => 'en',
        ], ['public_uuid' => ParameterType::BINARY]);
        $this->denied(fn() => $this->media->delete($owner, $asset->id, $asset->version), 'media.in_use');
        self::assertSame('ready', $this->media->asset($owner, $asset->id)->state);
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    public function testOtherConnectionCannotDeleteCatalogReservationDuringPhysicalPut(): void
    {
        $checks = 0;
        $this->storage->onPut = static function () use (&$checks): void {
            $other = SyntheticDatabase::connect();
            $other->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
            try {
                $other->transactional(static function () use ($other): void {
                    $other->executeStatement('DELETE FROM media_asset');
                });
                self::fail('Physical put allowed removal of its durable reservation.');
            } catch (LockWaitTimeoutException) {
                ++$checks;
            } finally {
                $other->close();
            }
        };
        $asset = $this->media->upload(
            $this->scenario->owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
        );
        self::assertSame(1, $checks);
        self::assertSame('ready', $asset->state);
        self::assertSame(SyntheticImages::png(), $this->media->original($this->scenario->owner, $asset->id)->content());
    }

    public function testPartialObjectLeftByInterruptedProcessCanResumeOnlyItsExactPreparingRequest(): void
    {
        $owner = $this->scenario->owner;
        $request = Identity::create();
        $bytes = SyntheticImages::png();
        $this->storage->interruptPartialPut = true;
        try {
            $this->media->upload($owner, $request, $bytes, $this->rights);
            self::fail('Partial object was reported ready.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.upload_pending', $failure->getMessage());
        }
        $this->denied(fn() => $this->media->upload($owner, $request, $bytes . 'changed', $this->rights),
            'media.identity_conflict');
        $asset = $this->media->upload($owner, $request, $bytes, $this->rights);
        self::assertSame('ready', $asset->state);
        self::assertSame($bytes, $this->media->original($owner, $asset->id)->content());
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->logs = new RecordingOperationLogger();
        $this->scenario = new PublicationScenario($this->logs);
        $this->factory = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-original-test-' . bin2hex(random_bytes(12));
        $this->storage = new ControlledOriginalStorage(new LocalOriginalStorage($this->directory));
        $this->media = $this->factory->media($this->storage);
        $this->rights = new RightsDeclaration(
            'cleared',
            'LicenseRef-Permission',
            'Invented rights holder',
            'Invented private usage assessment',
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (new FilesystemIterator($this->directory) as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}

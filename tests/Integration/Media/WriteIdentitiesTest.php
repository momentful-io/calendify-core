<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\OriginalPrivacyStorageProbe;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class WriteIdentitiesTest extends TestCase
{
    private PublicationScenario $s;
    private string $directory;

    public function testUploadUsesClientUuidAndExactCurrentAssetWithoutReceiptOrDuplicateFile(): void
    {
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media(
            new LocalOriginalStorage($this->directory),
        );
        $id = Identity::create();
        $rights = new RightsDeclaration();
        $asset = $media->upload($this->s->owner, $id, SyntheticImages::png(), $rights);
        self::assertEquals($id, $asset->id);
        self::assertEquals($asset, $media->upload($this->s->owner, $id, SyntheticImages::png(), $rights));
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
        try {
            $media->upload($this->s->owner, $id, SyntheticImages::png() . 'Different exact bytes', $rights);
            self::fail('UUID reused with other bytes.');
        } catch (DomainException $e) {
            self::assertSame('media.identity_conflict', $e->getMessage());
        }
        self::assertSame(SyntheticImages::png(), $media->original($this->s->owner, $id)->content());
    }

    public function testPlacementUuidAndAggregateConditionReplaceReceiptReplayAndDependentVersions(): void
    {
        $api = (new CoreServices($this->s->connection, $this->s->accounts->clock))->resources();
        $event = $this->s->event();
        $calendar = $this->s->calendar();
        $id = Identity::create();
        $draft = new MembershipDraft($calendar->id, $event->id);
        $placed = $api->collections->attach($this->s->owner, $id, $draft, '1');
        self::assertEquals($id, $placed->id);
        self::assertSame(
            $placed->collectionVersion,
            $api->collections->attach($this->s->owner, $id, $draft, $placed->collectionVersion)->collectionVersion,
        );
        try {
            $api->collections->attach($this->s->owner, $id, $draft, '1');
            self::fail('Stale condition replayed.');
        } catch (DomainException $e) {
            self::assertSame('write.precondition_failed', $e->getMessage());
        }
        $main = $api->entries->update(
            $this->s->owner,
            $event->id,
            '1',
            EntryPatch::in('en')->withMainCollection($calendar->id),
        );
        $edited = $api->entries->update(
            $this->s->owner,
            $event->id,
            $main->version,
            EntryPatch::in('en')->withTitle('Independent newer title'),
        );
        $removed = $api->collections->remove($this->s->owner, $calendar->id, $id, $placed->collectionVersion);
        self::assertSame((string) ((int) $edited->version + 1), $removed->contentVersion);
        self::assertSame('Independent newer title', $api->entries->get($this->s->owner, $event->id)?->title);
        self::assertNull(
            $this->s->connection->fetchOne(
                'SELECT main_collection_id FROM publication WHERE public_uuid=?',
                [$event->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testInterruptedOriginalDeletionKeepsCustodyAndRequiresItsCurrentRevisionToResume(): void
    {
        $storage = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory));
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media($storage);
        $asset = $media->upload($this->s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $storage->failBeforeRemove = true;
        try {
            $media->delete($this->s->owner, $asset->id, $asset->version);
            self::fail('Interrupted file removal completed.');
        } catch (RuntimeException $e) {
            self::assertSame('media.delete_pending', $e->getMessage());
        }
        $pending = $media->asset($this->s->owner, $asset->id);
        self::assertSame('deleting', $pending->state);
        self::assertNotSame($asset->version, $pending->version);
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
        try {
            $media->delete($this->s->owner, $asset->id, $asset->version);
            self::fail('Stale deletion condition.');
        } catch (DomainException $e) {
            self::assertSame('write.precondition_failed', $e->getMessage());
        }
        $media->delete($this->s->owner, $asset->id, $pending->version);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM media_asset'));
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    public function testExplicitPurgeRequiresCurrentAdministratorAndNeverDeletesReadyOriginals(): void
    {
        $storage = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory));
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media($storage);
        $maintenance = (new CoreServices($this->s->connection, $this->s->accounts->clock))->mediaMaintenance($storage);
        $ready = $media->upload($this->s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $pending = $media->upload($this->s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $storage->failBeforeRemove = true;
        try {
            $media->delete($this->s->owner, $pending->id, $pending->version);
            self::fail('Removal must stop.');
        } catch (RuntimeException $e) {
            self::assertSame('media.delete_pending', $e->getMessage());
        }
        try {
            $maintenance->purgeDeletions($this->s->owner);
            self::fail('Unprivileged maintenance.');
        } catch (AuthorizationDenied $e) {
            self::assertSame('roles.manage', $e->action);
        }
        self::assertSame(0, $storage->removes);
        self::assertSame(1, $maintenance->purgeDeletions($this->s->admin, 1));
        self::assertSame(0, $maintenance->purgeDeletions($this->s->admin, 1));
        self::assertSame(SyntheticImages::png(), $media->original($this->s->owner, $ready->id)->content());
        self::assertCount(1, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->directory = sys_get_temp_dir() . '/calendify-test-identities-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
        }
        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Api\IdentityAccess\Dto\AccountPatch;
use Calendify\Core\Api\IdentityAccess\Value\Preferences\AccountPreferences;
use Calendify\Core\Api\Media\Dto\MediaAttributionDeclaration;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\MediaApiInterface;
use Calendify\Core\Api\Media\Value\Crop;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\CatalogueQuery;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Publishing\Dto\MembershipDraft;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Publishing\Value\Catalogue\CategorySelection;
use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Calendar\Http\Serializer\OccurrencePageValues;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Tests\Fixtures\Media\ControlledOriginalStorage;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

final class MediaUsesTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $factory;
    private MediaApiInterface $media;
    private ControlledOriginalStorage $storage;
    private string $directory;
    private RightsDeclaration $rights;

    public function testPageCoversPreserveLocaleCreditsAndMetadataWithoutOriginalReads(): void
    {
        $s = $this->scenario;
        $owner = $s->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withAttribution(
                new MediaAttributionDeclaration('Invented photographer', 'https://example.invalid/source', true),
            ),
        );
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('en', 'English default', 'English caption', 'English credit')),
        );
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('de', 'Deutsches Bild', null, '')),
        );
        $event = $s->event();
        $calendar = $s->calendar();
        foreach ([$event, $calendar] as $publication) {
            $this->media->place(
                $owner,
                $publication->id,
                $publication->version,
                new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'English use')),
            );
            $this->media->place(
                $owner,
                $publication->id,
                $s->version($publication->id),
                new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('de', null, '')),
            );
        }
        // Family selection is checked within the existing admitted media read, before originals.
        self::assertNotNull($this->media->publication(null, $event->id, resource: 'entry'));
        self::assertNull($this->media->publication(null, $event->id, resource: 'collection'));
        self::assertNotNull($this->media->publication(null, $calendar->id, resource: 'collection'));
        self::assertNull($this->media->publication(null, $calendar->id, resource: 'entry'));
        self::assertNull($this->media->rendition(null, $event->id, 'cover', resource: 'collection'));
        $api = $this->factory->resources();
        $api->collections->attach(
            $owner,
            Identity::create(),
            new MembershipDraft($calendar->id, $event->id),
            $s->version($calendar->id),
        );
        $this->factory->personalMarks()->set($owner, $calendar->id, 'follow', true);
        $category = $this->factory
            ->categories()->create(
                $owner,
                $s->publisher,
                new CategoryDetails('picture', 'Picture category', ['de' => 'Bildkategorie']),
            );
        $api->entries->update(
            $owner,
            $event->id,
            $s->version($event->id),
            EntryPatch::in('en')->withCategories(new CategorySelection([$category->id])),
        );
        $place = $this->factory
            ->locations()->create($owner, $s->publisher, new LocationDetails('Bildort', city: 'Berlin'));
        $api->entries->update(
            $owner,
            $event->id,
            $s->version($event->id),
            EntryPatch::in('en')->withExistingLocation($place->id),
        );
        $single = $this->first($event->id, 'de-DE');
        $before = $this->storage->reads;
        $recording = new QueryRecording();
        $connection = SyntheticDatabase::connect(queryGate: $recording);
        try {
            $factory = new CoreFactory($connection, $s->accounts->clock);
            $page = $factory
                ->collectionOccurrences(str_repeat('invented-cover-key-', 3))->read(
                    null,
                    $calendar->id,
                    new OccurrenceQuery('2026-11-01', '2026-11-02', locale: 'de-DE'),
                );
            self::assertTrue($page->collection->mediaAvailable);
            self::assertSame('public', $page->collection->visibility);
            self::assertSame(1, $page->collection->subscriberCount);
            self::assertCount(1, $page->items);
            $view = $page->items[0]->publication;
            self::assertSame(['Deutsches Bild', '', ''],
                [$view->cover?->alt, $view->cover?->caption, $view->cover?->credit]);
            self::assertEquals($single, $view->cover);
            self::assertSame('Invented photographer', $view->cover?->requiredAttribution?->creator);
            self::assertSame('Bildort', $view->location?->details->label);
            self::assertSame('Bildkategorie', $view->categories[0]->details->labelFor('de-DE'));
            $values = (new OccurrencePageValues())->publication($view, 'de-DE');
            self::assertSame('Bildkategorie', $values['categories'][0]['label']);
            $wire = json_encode($values, JSON_THROW_ON_ERROR);
            foreach (['Private invented notes', 'storage_key', 'uploaded_by', (string) $asset->id] as $private) {
                self::assertStringNotContainsString($private, $wire);
            }
            $selects = array_filter(
                $recording->statements,
                static fn(string $sql): bool => str_contains($sql, 'FROM media_'),
            );
            self::assertLessThanOrEqual(
                6,
                \count($selects),
                'Cover use, ready rights and public-default batching must not regress when redundant read preparation is removed.',
            );
            $catalogue = $factory
                ->catalogueReader(str_repeat('invented-cover-key-', 3))->read(
                    null,
                    new CatalogueQuery(kind: 'content', locale: 'de-DE'),
                );
            self::assertCount(1, $catalogue->items);
            self::assertEquals($single, $catalogue->items[0]->cover);
            $personal = $factory
                ->personalStreamReader(str_repeat('invented-cover-key-', 3))->read(
                    $owner,
                    new OccurrenceQuery('2026-11-01', '2026-11-02', locale: 'de-DE'),
                );
            self::assertCount(1, $personal->items);
            self::assertEquals($single, $personal->items[0]->publication->cover);
            self::assertSame(
                'Bildkategorie',
                $personal->items[0]->publication->categories[0]->details->labelFor('de-DE'),
            );
            self::assertSame($before, $this->storage->reads);
        } finally {
            $connection->close();
        }
    }

    private function first(Identity $publication, string $locale = 'en'): MediaView
    {
        $views = $this->media->publication(null, $publication, $locale);
        self::assertNotNull($views);
        self::assertArrayHasKey(0, $views);

        return $views[0];
    }

    public function testPageCoversExcludePrivateOwnersAndRecheckRestrictedOrUnknownRights(): void
    {
        $s = $this->scenario;
        $owner = $s->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $calendar = $s->calendar();
        $visible = $s->event('visible-cover');
        $private = $s->event('private-cover', 'private');
        foreach ([$visible, $private] as $publication) {
            $this->media->place(
                $owner,
                $publication->id,
                $publication->version,
                new MediaUseInput(
                    $asset->id,
                    $asset->version,
                    'cover',
                    new MediaText('en', $publication === $private ? 'Secret private cover' : 'Visible cover'),
                ),
            );
            $this->factory->resources()->collections->attach(
                $owner,
                Identity::create(),
                new MembershipDraft($calendar->id, $publication->id),
                $s->version($calendar->id),
            );
        }
        $query = new OccurrenceQuery('2026-11-01', '2026-11-02');
        $reader = $this->factory->collectionOccurrences(str_repeat('invented-cover-key-', 3));
        $before = $this->storage->reads;
        $page = $reader->read(null, $calendar->id, $query);
        self::assertCount(1, $page->items);
        self::assertSame('Visible cover', $page->items[0]->publication->cover?->alt);
        self::assertStringNotContainsString('Secret private cover', serialize($page));
        self::assertCount(2, $reader->read($owner, $calendar->id, $query)->items);
        $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(new RightsDeclaration('restricted')),
        );
        self::assertNull($reader->read(null, $calendar->id, $query)->items[0]->publication->cover);
        $knownRights = $s->connection->fetchOne(
            'SELECT rights FROM media_asset WHERE public_uuid=?',
            [$asset->id->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->executeStatement(
            'UPDATE media_asset SET rights=? WHERE public_uuid=?',
            ['{"schema":"urn:example:unknown-rights:1","data":{"private":"do not expose"}}', $asset->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        self::assertNull($reader->read(null, $calendar->id, $query)->items[0]->publication->cover);
        $s->connection->executeStatement(
            'UPDATE media_asset SET rights=? WHERE public_uuid=?',
            [$knownRights, $asset->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $current = $this->media->asset($owner, $asset->id);
        $this->media->update($owner, $asset->id, $current->version, MediaPatch::empty()->withRights($this->rights));
        $crop = '{"schema":"urn:example:unknown-crop:1","data":{"private":"preserve this selector"}}';
        $s->connection->executeStatement('UPDATE media_use SET crop_recipe=?', [$crop]);
        $storedCrop = $s->connection->fetchOne('SELECT crop_recipe FROM media_use LIMIT 1');
        $page = $reader->read(null, $calendar->id, $query);
        self::assertNull($page->items[0]->publication->cover);
        self::assertTrue(
            $page->items[0]->publication->mediaAvailable,
            'Projection support is independent of whether a presentable cover exists.',
        );
        self::assertSame(
            $storedCrop,
            $s->connection->fetchOne('SELECT crop_recipe FROM media_use LIMIT 1'),
            'Reading must preserve the stored JSON bytes on either engine.',
        );
        self::assertSame($before, $this->storage->reads);
    }

    public function testReusableOriginalAndStableContextIdentitySurviveReplacementAndOtherUseRemoval(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload(
            $owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $this->scenario->publisher,
        );
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $input = new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Initial'));
        $event = $this->media->place($owner, $event->id, $event->version, $input);
        $calendar = $this->media->place($owner, $calendar->id, $calendar->version, $input);
        $before = $this->first($event->id);
        $event = $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Changed')),
        );
        $after = $this->first($event->id);
        self::assertSame((string) $before->id, (string) $after->id);
        self::assertSame('Changed', $after->alt);
        $this->media->removeUse($owner, $calendar->id, $calendar->version, 'cover', 'en');
        self::assertSame([], $this->media->publication(null, $calendar->id));
        self::assertNotNull($this->media->rendition(null, $event->id, 'cover'));
        self::assertSame(SyntheticImages::png(), $this->media->original($owner, $asset->id)->content());
        $this->denied(fn() => $this->media->delete($owner, $asset->id, $asset->version), 'media.in_use');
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

    public function testLocalizedNullInheritsWhileEmptyIsExplicitAndPrivateNotesAreAbsent(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(
                new MediaText('en', 'English original', 'English caption', 'Invented photographer'),
            ),
        );
        $asset = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(new MediaText('de', 'German original', null, '')),
        );
        $event = $this->scenario->event();
        $event = $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'English use')),
        );
        $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('de', null, '')),
        );
        $view = $this->first($event->id, 'de-DE');
        self::assertSame(['German original', '', '', 'LicenseRef-Permission', 'Invented holder'],
            [$view->alt, $view->caption, $view->credit, $view->license, $view->rightsHolder]);
        self::assertSame('English use', $this->first($event->id, 'fr-FR')->alt);
        self::assertSame(
            [
                'id',
                'slot',
                'locale',
                'alt',
                'caption',
                'credit',
                'license',
                'rightsHolder',
                'width',
                'height',
                'requiredAttribution',
            ],
            array_keys(get_object_vars($view)),
        );
        self::assertNull($view->requiredAttribution);
        self::assertStringNotContainsString('Private invented', json_encode($view, JSON_THROW_ON_ERROR));
    }

    public function testPlacementNeedsBothCurrentOriginalUseAndPublicationManagementWithBothVersions(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload(
            $owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $this->scenario->publisher,
        );
        $event = $this->scenario->event();
        $input = new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en'));
        foreach ([['media.manage', 'event.manage'], ['media.use']] as $index => $permissions) {
            $editor = $this->scenario->editor('Editor' . ($index + 1), $permissions);
            $this->denied(fn() => $this->media->place($editor, $event->id, $event->version, $input),
                0 === $index ? 'resource.not_found' : 'access.denied');
        }
        $editor = $this->scenario->editor('BothEditor', ['media.use', 'event.manage']);
        $choices = $this->media->choices($editor, $this->scenario->publisher);
        self::assertCount(1, $choices->items);
        self::assertSame(['id', 'version', 'state', 'mime', 'width', 'height', 'previewAvailable'],
            array_keys(get_object_vars($choices->items[0])));
        self::assertNotNull($this->media->preview($editor, $asset->id));
        $this->denied(fn() => $this->media->asset($editor, $asset->id), 'resource.not_found');
        $this->denied(fn() => $this->media->place($editor, $event->id, '999', $input), 'write.precondition_failed');
        $this->denied(
            fn() => $this->media->place(
                $editor,
                $event->id,
                $event->version,
                new MediaUseInput($asset->id, '999', 'cover', new MediaText('en')),
            ),
            'write.precondition_failed',
        );
        $this->media->place($editor, $event->id, $event->version, $input);
        self::assertSame('cover', $this->first($event->id)->slot);
    }

    public function testCurrentAudienceAndModerationBlockPreviouslyReadableImageBeforeFileAccess(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $event = $this->scenario->event();
        $event = $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en')),
        );
        self::assertNotNull($this->media->rendition(null, $event->id, 'cover'));
        $event = $this->factory->resources()->entries->update(
            $owner,
            $event->id,
            $event->version,
            EntryPatch::in('en')->withVisibility('private')->withState('published'),
        );
        $before = $this->storage->reads;
        self::assertNull($this->media->rendition(null, $event->id, 'cover'));
        self::assertNull($this->media->publication(null, $event->id));
        self::assertSame($before, $this->storage->reads);
        self::assertNotNull($this->media->rendition($owner, $event->id, 'cover'));
        $this->factory->moderation()->hold($this->scenario->admin, $event->id, $event->version, 'Invented hold');
        $before = $this->storage->reads;
        self::assertNull($this->media->rendition($owner, $event->id, 'cover'));
        self::assertSame($before, $this->storage->reads);
    }

    public function testChangedOrUnknownRightsCannotBeBypassedByAnOldImageAddress(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $event = $this->scenario->event();
        $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en')),
        );
        self::assertNotNull($this->media->rendition(null, $event->id, 'cover'));
        $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(new RightsDeclaration('restricted')),
        );
        $before = $this->storage->reads;
        self::assertNull($this->media->rendition(null, $event->id, 'cover'));
        self::assertSame([], $this->media->publication(null, $event->id));
        self::assertSame($before, $this->storage->reads);
        $unknown = '{"schema":"urn:calendify:payload:media-rights:99","data":{"status":"cleared"}}';
        $this->scenario->connection->executeStatement(
            'UPDATE media_asset SET rights=? WHERE public_uuid=?',
            [$unknown, $asset->id->bytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->denied(fn() => $this->media->rendition(null, $event->id, 'cover'), 'media.unsupported_payload');
        self::assertSame($before, $this->storage->reads);
    }

    public function testContextCropProducesDerivativeAndUnknownRecipeIsPreservedWithoutReadingOriginal(): void
    {
        $owner = $this->scenario->owner;
        $original = SyntheticImages::png();
        $asset = $this->media->upload($owner, Identity::create(), $original, $this->rights);
        $event = $this->scenario->event();
        $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en'), new Crop(0, 0, 5000, 10000)),
        );
        $image = $this->media->rendition(null, $event->id, 'cover');
        self::assertNotNull($image);
        self::assertSame([40, 40, 'image/png'], [$image->width, $image->height, $image->mime]);
        self::assertNotSame($original, $image->content());
        self::assertSame($original, $this->media->original($owner, $asset->id)->content());
        $unknown = '{"schema":"urn:calendify:payload:media-crop:99","data":{}}';
        $this->scenario->connection->executeStatement('UPDATE media_use SET crop_recipe=?', [$unknown]);
        $stored = $this->scenario->connection->fetchOne('SELECT crop_recipe FROM media_use');
        $before = $this->storage->reads;
        $this->denied(fn() => $this->media->rendition(null, $event->id, 'cover'), 'media.unsupported_payload');
        self::assertSame($before, $this->storage->reads);
        self::assertSame($stored, $this->scenario->connection->fetchOne('SELECT crop_recipe FROM media_use'));
    }

    public function testPublisherAvatarUsesIndependentAudienceAndRemainsManageable(): void
    {
        $s = $this->scenario;
        $publishers = $this->factory->resources()->accounts;
        $asset = $this->media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $s->publisher,
        );
        $state = $publishers->currentVersion($s->owner, $s->publisher);
        $saved = $this->media->setAvatar($s->owner, $s->publisher, $state->version, $asset->id, $asset->version);
        self::assertTrue($publishers->profile($s->owner, $s->publisher)?->hasAvatar);
        $before = $this->storage->reads;
        self::assertNull($this->media->avatar(null, $s->publisher));
        self::assertSame($before, $this->storage->reads);
        $image = $this->media->avatar($s->owner, $s->publisher);
        self::assertNotNull($image);
        self::assertSame([256, 256], [$image->width, $image->height]);
        self::assertEquals($s->publisher, $this->media->avatarView($s->owner, $s->publisher)?->id);
        self::assertFalse($this->factory->resources()->accounts->settings($s->owner)->hasAvatar);
        $this->denied(fn() => $this->media->delete($s->owner, $asset->id, $asset->version), 'media.in_use');
        $this->denied(fn() => $this->media->setAvatar($s->owner, $s->publisher, $state->version, null),
            'write.precondition_failed');
        $manager = $s->editor('ProfileManager', ['publisher.manage', 'media.use']);
        self::assertNull($publishers->profile($manager, $s->publisher));
        self::assertNull($this->media->avatarView($manager, $s->publisher));
        $cleared = $this->media->setAvatar(
            $manager,
            $s->publisher,
            $publishers->currentVersion($manager, $s->publisher)->version,
            null,
        );
        self::assertFalse($publishers->profile($s->owner, $s->publisher)?->hasAvatar);
        self::assertSame($cleared->version, $publishers->currentVersion($manager, $s->publisher)->version);
        self::assertSame(SyntheticImages::png(), $this->media->original($s->owner, $asset->id)->content());
    }

    public function testPublicPublisherAvatarRequiresPublisherAssetAndCurrentRights(): void
    {
        $s = $this->scenario;
        $publishers = $this->factory->resources()->accounts;
        $publisher = $publishers->createManaged($s->owner, 'Public publisher', 'public');
        $personal = $this->media->upload($s->owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $this->denied(
            fn() => $this->media->setAvatar($s->owner, $publisher->id, '1', $personal->id, $personal->version),
            'media.publisher_asset_required',
        );
        $other = $this->media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $s->publisher,
        );
        $this->denied(fn() => $this->media->setAvatar($s->owner, $publisher->id, '1', $other->id, $other->version),
            'media.publisher_asset_required');
        $uncleared = $this->media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration(),
            $publisher->id,
        );
        $this->denied(
            fn() => $this->media->setAvatar($s->owner, $publisher->id, '1', $uncleared->id, $uncleared->version),
            'media.avatar_unavailable',
        );
        $asset = $this->media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            $this->rights,
            $publisher->id,
        );
        $saved = $this->media->setAvatar($s->owner, $publisher->id, '1', $asset->id, $asset->version);
        self::assertNotNull($this->media->avatar(null, $publisher->id));
        $this->media->update(
            $s->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(new RightsDeclaration('restricted')),
        );
        $before = $this->storage->reads;
        self::assertNull($this->media->avatar(null, $publisher->id));
        self::assertSame($before, $this->storage->reads);
        $this->denied(fn() => $this->media->setAvatar($s->owner, $publisher->id, $saved->version, null),
            'write.precondition_failed');
        $this->media->setAvatar(
            $s->owner,
            $publisher->id,
            $publishers->currentVersion($s->owner, $publisher->id)->version,
            null,
        );
        self::assertFalse($publishers->profile(null, $publisher->id)?->hasAvatar);
    }

    public function testOrdinaryAccountAvatarUsesCurrentProfilePrivacyAndSquareRendition(): void
    {
        $owner = $this->scenario->accounts->active('AvatarOwner', 'avatar.owner@example.invalid');
        $reader = $this->scenario->accounts->active('AvatarReader', 'avatar.reader@example.invalid');
        $accounts = $this->factory->resources()->accounts;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $settings = $accounts->settings($owner);
        $saved = $this->media->setAvatar($owner, $owner->id, $settings->version, $asset->id, $asset->version);
        self::assertNotSame($settings->version, $saved->version);
        self::assertTrue($saved->hasAvatar);
        foreach ([null, $reader, $this->scenario->admin] as $viewer) {
            $before = $this->storage->reads;
            self::assertNull($this->media->avatar($viewer, $owner->id));
            self::assertSame($before, $this->storage->reads);
        }
        $image = $this->media->avatar($owner, $owner->id);
        self::assertNotNull($image);
        self::assertSame([256, 256, 'image/png'], [$image->width, $image->height, $image->mime]);
        $view = $this->media->avatarView($owner, $owner->id);
        self::assertNotNull($view);
        self::assertSame((string) $owner->id, (string) $view->id);
        $saved = $accounts->update(
            $owner,
            $owner->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Invented avatar name')->withProfileVisibility('registered')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        self::assertNull($this->media->avatar(null, $owner->id));
        self::assertNotNull($this->media->avatar($reader, $owner->id));
        $accounts->update(
            $owner,
            $owner->id,
            $saved->version,
            AccountPatch::empty()->withDisplayName('Invented avatar name')->withProfileVisibility('public')
                ->withPreferences(new AccountPreferences())->withoutBiography()->withoutWebsite(),
        );
        self::assertNotNull($this->media->avatar(null, $owner->id));
    }

    public function testUnclearedImageCannotBecomeAnInvisibleAssignedAvatar(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $accounts = $this->factory->resources()->accounts;
        $settings = $accounts->settings($owner);
        self::assertFalse($settings->hasAvatar);
        $this->denied(
            fn() => $this->media->setAvatar($owner, $owner->id, $settings->version, $asset->id, $asset->version),
            'media.avatar_unavailable',
        );
        self::assertFalse($accounts->settings($owner)->hasAvatar);
        self::assertSame($settings->version, $accounts->settings($owner)->version);
    }

    public function testAvatarClearPreservesOriginalAndAssetChangesInvalidateOwnerVersion(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $settings = $this->factory->resources()->accounts->settings($owner);
        $saved = $this->media->setAvatar($owner, $owner->id, $settings->version, $asset->id, $asset->version);
        $this->denied(fn() => $this->media->setAvatar($owner, $owner->id, $settings->version, null),
            'write.precondition_failed');
        $changed = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(new RightsDeclaration('restricted')),
        );
        self::assertNull($this->media->avatar($owner, $owner->id));
        $this->denied(fn() => $this->media->setAvatar($owner, $owner->id, $saved->version, null),
            'write.precondition_failed');
        $current = $this->factory->resources()->accounts->settings($owner);
        self::assertSame((string) ((int) $saved->version + 1), $current->version);
        $this->media->setAvatar($owner, $owner->id, $current->version, null);
        self::assertSame(SyntheticImages::png(), $this->media->original($owner, $asset->id)->content());
        $this->media->delete($owner, $asset->id, $changed->version);
        self::assertCount(0, iterator_to_array(new FilesystemIterator($this->directory)));
    }

    public function testAvatarDoesNotBorrowAnotherHumanPrivateOriginalOrBypassVersionChecks(): void
    {
        $owner = $this->scenario->owner;
        $other = $this->scenario->accounts->active('OtherImageOwner', 'other.image@example.invalid');
        $asset = $this->media->upload($other, Identity::create(), SyntheticImages::png(), $this->rights);
        $settings = $this->factory->resources()->accounts->settings($owner);
        $this->denied(
            fn() => $this->media->setAvatar($owner, $owner->id, $settings->version, $asset->id, $asset->version),
            'resource.not_found',
        );
        $own = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $this->denied(fn() => $this->media->setAvatar($owner, $owner->id, $settings->version, $own->id, '999'),
            'write.precondition_failed');
        self::assertNull($this->media->avatar($owner, $owner->id));
    }

    public function testCommonAvatarTargetKeepsAnotherHumanProfilePrivateFromPublishingManagers(): void
    {
        $s = $this->scenario;
        $owner = $s->accounts->active('PrivateAvatarOwner', 'private.avatar@example.invalid');
        $manager = $s->accounts->active('GlobalProfileManager', 'global.manager@example.invalid');
        $s->accounts->grant($manager, $s->accounts->role(['publisher.manage', 'media.use']));
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $accounts = $this->factory->resources()->accounts;
        $saved = $this->media->setAvatar(
            $owner,
            $owner->id,
            $accounts->settings($owner)->version,
            $asset->id,
            $asset->version,
        );
        $reads = $this->storage->reads;
        $this->denied(fn() => $this->media->setAvatar($manager, $owner->id, $saved->version, null),
            'resource.not_found',
        );
        self::assertSame($reads, $this->storage->reads);
        self::assertTrue($accounts->settings($owner)->hasAvatar);
        self::assertSame($saved->version, $accounts->settings($owner)->version);
    }

    public function testPrivatePermissionNoteEditDoesNotSignalThroughPublicPublicationVersion(): void
    {
        $owner = $this->scenario->owner;
        $asset = $this->media->upload($owner, Identity::create(), SyntheticImages::png(), $this->rights);
        $event = $this->scenario->event();
        $placed = $this->media->place(
            $owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en')),
        );
        $before = $this->media->publication(null, $event->id);
        $changed = $this->media->update(
            $owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(
                new RightsDeclaration(
                    'cleared',
                    $this->rights->license,
                    $this->rights->rightsHolder,
                    'Different private assessment',
                ),
            ),
        );
        self::assertNotSame($asset->version, $changed->version);
        self::assertSame($placed->version, $this->scenario->version($event->id));
        self::assertEquals($before, $this->media->publication(null, $event->id));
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
        $this->directory = sys_get_temp_dir() . '/calendify-use-test-' . bin2hex(random_bytes(12));
        $this->storage = new ControlledOriginalStorage(new LocalOriginalStorage($this->directory));
        $this->media = $this->factory->media($this->storage);
        $this->rights = new RightsDeclaration(
            'cleared',
            'LicenseRef-Permission',
            'Invented holder',
            'Private invented notes',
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

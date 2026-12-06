<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Api\Media\Dto\MediaAttributionDeclaration;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MediaPatchTest extends TestCase
{
    private PublicationScenario $s;
    private string $directory;

    public function testRightsTextAndAttributionShareOneRevisionAndOneRelatedInvalidation(): void
    {
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media(
            new LocalOriginalStorage($this->directory),
        );
        $asset = $media->upload(
            $this->s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented owner'),
        );
        $event = $this->s->event();
        $placed = $media->place(
            $this->s->owner,
            $event->id,
            '1',
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en')),
        );
        $patch = MediaPatch::empty()->withRights(
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented new holder'),
        )->withText(new MediaText('en', '', 'Caption'))->withAttribution(
            new MediaAttributionDeclaration('Credited creator', 'https://example.invalid/source', true),
        );
        $saved = $media->update($this->s->owner, $asset->id, $asset->version, $patch);
        self::assertSame((string) ((int) $asset->version + 1), $saved->version);
        self::assertSame((string) ((int) $placed->version + 1), $this->s->version($event->id));
        self::assertSame('', $media->defaultText($this->s->owner, $asset->id, 'en')->alt);
        self::assertSame('Credited creator', $media->attribution($this->s->owner, $asset->id)->creator);
        self::assertSame(
            $saved->version,
            $media->update($this->s->owner, $asset->id, $saved->version, $patch)->version,
        );
        self::assertSame(SyntheticImages::png(), $media->original($this->s->owner, $asset->id)->content());
        try {
            $media->update($this->s->owner, $asset->id, $asset->version, $patch);
            self::fail('Stale aggregate revision.');
        } catch (DomainException $e) {
            self::assertSame('write.precondition_failed', $e->getMessage());
        }
    }

    public function testInvalidAttributionRollsBackAllOtherMetadata(): void
    {
        $media = (new CoreServices($this->s->connection, $this->s->accounts->clock))->media(
            new LocalOriginalStorage($this->directory),
        );
        $asset = $media->upload($this->s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        try {
            $media->update(
                $this->s->owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withText(new MediaText('en', 'Must not persist'))->withRights(
                    new RightsDeclaration('restricted'),
                )->withAttribution(new MediaAttributionDeclaration('Creator', 'javascript:invalid', true)),
            );
            self::fail('Invalid attribution accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('media.invalid_attribution', $e->getMessage());
        }
        self::assertEquals($asset, $media->asset($this->s->owner, $asset->id));
        self::assertNull($media->defaultText($this->s->owner, $asset->id, 'en')->alt);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->directory = sys_get_temp_dir() . '/calendify-test-media-' . bin2hex(random_bytes(8));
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

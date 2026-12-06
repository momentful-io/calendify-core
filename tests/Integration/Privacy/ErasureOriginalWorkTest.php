<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\OriginalPrivacyStorageProbe;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/** Actual generated image files and invented SQL only; no real upload, source record or backup. */
final class ErasureOriginalWorkTest extends TestCase
{
    private const string PRIVATE = 'Invented unrelated embedded uploader sentinel';
    private PublicationScenario $scenario;
    private CoreFactory $core;
    private ErasureLog $log;
    private AccountStateCleanup $cleanup;
    private OriginalPrivacyStorageProbe $store;
    private AuthenticatedAccount $subject;
    private string $directory;

    public function testSharedPublisherOriginalIsBlockedUntilItsPrivateBytesAndCatalogAreReconciled(): void
    {
        $asset = $this->upload();
        $before = $this->row($asset);
        $api = $this->api();
        $this->store->failBeforeReplace = true;
        $receipt = $this->confirm($api);
        self::assertTrue($receipt->cleanupPending);
        $pending = $this->row($asset);
        self::assertSame('privacy', $pending['state']);
        self::assertNull($pending['uploaded_by']);
        self::assertSame($before['sha256'], $pending['sha256']);
        self::assertStringContainsString(self::PRIVATE, $this->store->read((string) $pending['storage_key'], 100000));
        self::assertFalse($this->subjectExists());
        self::assertSame(1, $this->workCount());
        $this->failure(fn() => $this->core
            ->media($this->store)->original($this->scenario->owner, $asset), 'media.original_not_ready');
        self::assertTrue($api->cleanup($this->subject->id, 1));
        $after = $this->row($asset);
        self::assertSame('ready', $after['state']);
        self::assertSame(1, (int) $after['privacy_required']);
        self::assertSame(0, $this->workCount());
        $bytes = $this->core->media($this->store)->original($this->scenario->owner, $asset)->content();
        self::assertStringNotContainsString(self::PRIVATE, $bytes);
        self::assertSame(hash('sha256', $bytes, true), $after['sha256']);
        $rights = json_decode((string) $after['rights'], true, flags: \JSON_THROW_ON_ERROR)['data'];
        self::assertSame(['cleared', 'CC-BY-4.0', 'Required survivor credit', 'Declared necessary usage'],
            [$rights['status'], $rights['license'], $rights['rightsHolder'], $rights['usageNotes']]);
        self::assertArrayNotHasKey('confirmedBy', $rights);
        self::assertSame([80, 40], [(int) $after['width'], (int) $after['height']]);
    }

    private function upload(): Identity
    {
        return $this->core
            ->media($this->store)->upload(
                $this->subject,
                Identity::create(),
                SyntheticImages::png() . self::PRIVATE,
                new RightsDeclaration('cleared', 'CC-BY-4.0', 'Required survivor credit', 'Declared necessary usage'),
                $this->scenario->publisher,
            )->id;
    }

    /** @return array<string,mixed> */
    private function row(Identity $asset): array
    {
        return $this->scenario->connection->fetchAssociative(
            'SELECT * FROM media_asset WHERE public_uuid=?',
            [$asset->bytes()],
            [ParameterType::BINARY],
        ) ?: throw new LogicException('synthetic.original_missing');
    }

    private function api(int $cleanupLimit = 100): AccountErasure
    {
        $accounts = $this->scenario->accounts;

        return InjectedServices::make(
            AccountErasure::class,
            [
                $this->scenario->connection,
                $accounts->hasher,
                $accounts->clock,
                $accounts->limits,
                $this->log,
                new NullLogger(),
                [$this->cleanup],
                'cleanupLimit' => $cleanupLimit,
            ],
        );
    }

    private function confirm(AccountErasure $api): AccountErasureResult
    {
        return $api->confirm($this->subject, TestAccounts::PASSWORD, $this->scenario->accounts->address);
    }

    private function subjectExists(): bool
    {
        return false !== $this->scenario->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->subject->id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function workCount(): int
    {
        return (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM media_privacy_work');
    }

    private function failure(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected ' . $code);
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testSurvivingLivePlacementsKeepTheirIdentityTextAndRenditionThroughUploaderErasure(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $version = $media->asset($this->scenario->owner, $asset)->version;
        $version = $media->update(
            $this->scenario->owner,
            $asset,
            $version,
            MediaPatch::empty()->withText(new MediaText('en', null, null, 'Retained original credit')),
        )->version;
        $event = $this->scenario->event();
        $calendar = $this->scenario->calendar();
        $input = new MediaUseInput(
            $asset,
            $version,
            'cover',
            new MediaText('en', 'Retained use alt', 'Retained caption'),
        );
        $media->place($this->scenario->owner, $event->id, $event->version, $input);
        $media->place($this->scenario->owner, $calendar->id, $calendar->version, $input);
        $before = $media->publication(null, $event->id);
        self::assertNotNull($before);
        self::assertCount(1, $before);
        $api = $this->api();
        self::assertFalse($this->confirm($api)->cleanupPending);
        $after = $media->publication(null, $event->id);
        self::assertNotNull($after);
        self::assertCount(1, $after);
        self::assertSame((string) $before[0]->id, (string) $after[0]->id);
        self::assertSame(['Retained use alt', 'Retained caption', 'Retained original credit'],
            [$after[0]->alt, $after[0]->caption, $after[0]->credit]);
        self::assertNotNull($media->rendition(null, $event->id, 'cover'));
        self::assertNotNull($media->rendition(null, $calendar->id, 'cover'));
        self::assertStringNotContainsString(self::PRIVATE, $media->original($this->scenario->owner, $asset)->content());
        self::assertFalse($this->subjectExists());
    }

    public function testErasingANonuploaderCoownerPreservesTheOtherOwnersPrivateOriginalAndLiveUse(): void
    {
        $media = $this->core->media($this->store);
        $bytes = SyntheticImages::png() . 'Invented other-owner private metadata';
        $asset = $media->upload(
            $this->scenario->owner,
            Identity::create(),
            $bytes,
            new RightsDeclaration('cleared', 'CC-BY-4.0', 'Retained other-owner credit'),
        );
        $target = new OwnershipTarget('media', $asset->id);
        $ownership = $this->core->ownership();
        $state = $ownership->state($this->scenario->owner, $target);
        $offer = $ownership->propose(
            $this->scenario->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $this->subject->id,
        );
        $ownership->accept($this->subject, $offer->id, $offer->version);
        $this->subject = $this->scenario->accounts->login->password(
            'OriginalUploader',
            TestAccounts::PASSWORD,
            $this->scenario->accounts->address,
        );
        $event = $this->scenario->event();
        $version = $media->asset($this->scenario->owner, $asset->id)->version;
        $media->place(
            $this->scenario->owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $version, 'cover', new MediaText('en', 'Other-owner use')),
        );
        $before = $this->row($asset->id);
        $api = $this->api();
        self::assertFalse($this->confirm($api)->cleanupPending);
        self::assertSame($bytes, $media->original($this->scenario->owner, $asset->id)->content());
        self::assertSame($before['rights'], $this->row($asset->id)['rights']);
        self::assertEquals([$this->scenario->owner->id], $ownership->state($this->scenario->owner, $target)->owners);
        self::assertNotNull($media->rendition(null, $event->id, 'cover'));
        self::assertSame(0, $this->workCount());
    }

    public function testPhysicalPublicationFollowedBySqlRollbackRetainsRecognizableTargetAndPendingWork(): void
    {
        $asset = $this->upload();
        $api = $this->api();
        $this->store->failAfterReplace = true;
        $receipt = $this->confirm($api);
        self::assertTrue($receipt->cleanupPending);
        $pending = $this->row($asset);
        self::assertSame('privacy', $pending['state']);
        self::assertSame(1, $this->workCount());
        $physical = $this->store->read((string) $pending['storage_key'], 100000);
        self::assertStringNotContainsString(self::PRIVATE, $physical);
        self::assertNotSame($pending['sha256'], hash('sha256', $physical, true));
        self::assertTrue($api->cleanup($this->subject->id));
        self::assertSame(
            $physical,
            $this->core
                ->media($this->store)->original($this->scenario->owner, $asset)->content(),
        );
        self::assertSame(0, $this->workCount());
    }

    public function testBoundedTwoOriginalCleanupCannotCompleteWhileTheSecondObjectIsStillPending(): void
    {
        $first = $this->upload();
        $second = $this->upload();
        $api = $this->api(1);
        $receipt = $this->confirm($api);
        self::assertTrue($receipt->cleanupPending);
        self::assertSame(1, $this->workCount());
        self::assertSame('ready', $this->row($first)['state']);
        self::assertSame('privacy', $this->row($second)['state']);
        self::assertTrue($api->cleanup($this->subject->id, 1));
        self::assertSame(0, $this->workCount());
        self::assertSame('ready', $this->row($second)['state']);
    }

    public function testRichProvenanceRequiresExplicitDispositionBeforeConfirmedUploaderErasure(): void
    {
        $asset = $this->upload();
        $this->scenario->connection->executeStatement(
            "UPDATE media_asset SET provenance=JSON_SET(provenance,'$.data.creator','Invented attribution needing explicit reconciliation') WHERE public_uuid=?",
            [$asset->bytes()],
            [ParameterType::BINARY],
        );
        $api = $this->api();
        $this->failure(fn() => $this->confirm($api), 'erasure.provenance_reconciliation_required');
        self::assertTrue($this->subjectExists());
        self::assertSame(0, \count($this->log->accounts($this->scenario->accounts->clock->now())));
        self::assertSame(0, $this->workCount());
        self::assertSame('ready', $this->row($asset)['state']);
        self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->core = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->subject = $this->scenario->editor('OriginalUploader', ['media.manage']);
        $this->directory = sys_get_temp_dir() . '/calendify-erasure-original-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory . '/log');
        $this->store = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory . '/originals'));
        $this->cleanup = $this->core->erasureOriginals($this->store);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            foreach (
                new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST,
                ) as $entry
            ) {
                self::assertInstanceOf(SplFileInfo::class, $entry);
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->directory);
        }
    }
}

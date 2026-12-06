<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Dto\OwnershipRole;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\OriginalPrivacyStorageProbe;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/** Generated image files and disposable invented SQL only; never real uploads/backups. */
final class ErasureMediaDeletionTest extends TestCase
{
    private PublicationScenario $base;
    private CoreFactory $core;
    private ErasureLog $log;
    private AccountStateCleanup $cleanup;
    private OriginalPrivacyStorageProbe $store;
    private string $directory;

    /** @return iterable<string,array{bool}> */
    public static function physicalFailures(): iterable
    {
        yield 'before remove' => [false];
        yield 'after remove' => [true];
    }

    /** @return iterable<string,array{bool}> */
    public static function mediaScopes(): iterable
    {
        yield 'publisher asset' => [true];
        yield 'personal asset' => [false];
    }

    #[DataProvider('mediaScopes')]
    public function testCommittedSqlMinimizesOwnedMediaBeforePendingPhysicalCleanup(bool $publisher): void
    {
        $s = $this->base;
        $asset = $this->upload($publisher);
        $event = $s->event(visibility: 'private');
        $media = $this->core->media($this->store);
        $media->update(
            $s->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withText(
                new MediaText('en', 'Private alt sentinel', 'Private caption sentinel', 'Private credit sentinel'),
            ),
        );
        $asset = $media->asset($s->owner, $asset->id);
        $media->place(
            $s->owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Private use sentinel')),
        );
        $before = $this->row($asset->id);
        $this->store->failBeforeRemove = true;
        $receipt = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertFalse($s->connection->isTransactionActive());
        $pending = $this->row($asset->id);
        self::assertSame('deleting', $pending['state']);
        self::assertNull($pending['publisher_id']);
        self::assertNull($pending['uploaded_by']);
        self::assertSame(str_repeat("\0", 32), $pending['sha256']);
        foreach (['rights', 'provenance'] as $field) {
            self::assertStringNotContainsString('Private', (string) $pending[$field]);
            self::assertStringNotContainsString((string) $s->owner->id, (string) $pending[$field]);
        }
        foreach (['publisher', 'publication', 'media_text', 'media_use'] as $table) {
            self::assertSame(0, $this->rows($table), $table);
        }
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame([$s->admin->id->bytes()],
            $s->connection->fetchFirstColumn(
                'SELECT a.public_uuid FROM ownership_scope o JOIN account a ON a.id=o.publisher_id',
            ));
        self::assertSame(0, $this->store->removes);
        self::assertStringContainsString(
            'Invented private embedded marker',
            $this->store->read((string) $before['storage_key'], 100000),
        );
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertSame(1, $this->store->removes);
        self::assertSame([0, 0], [$this->rows('media_asset'), $this->rows('media_deletion_work')]);
        $this->refused(fn() => $this->store->read((string) $before['storage_key'], 100000),
            'media.original_unavailable',
        );
    }

    private function upload(bool $publisher = true): MediaAsset
    {
        return $this->core
            ->media($this->store)->upload(
                $this->base->owner,
                Identity::create(),
                SyntheticImages::png() . 'Invented private embedded marker',
                new RightsDeclaration(
                    'cleared',
                    'LicenseRef-Permission',
                    'Private rights holder sentinel',
                    'Private usage notes sentinel',
                ),
                $publisher ? $this->base->publisher : null,
            );
    }

    /** @return array<string,mixed> */
    private function row(Identity $id): array
    {
        return $this->base->connection->fetchAssociative(
            'SELECT * FROM media_asset WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        ) ?: throw new LogicException('synthetic.asset_missing');
    }

    private function confirm(): AccountErasureResult
    {
        $s = $this->base;

        return $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
    }

    private function api(): AccountErasure
    {
        $s = $this->base;

        return (new SecurityFactory(
            $s->connection,
            $s->accounts->clock,
            $s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))->accountErasure($s->accounts->hasher, $this->log, [$this->cleanup]);
    }

    private function rows(string $table): int
    {
        if ('publisher' === $table) {
            return (int) $this->base->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'");
        }

        return (int) $this->base->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
    }

    private function refused(callable $work, string $code): void
    {
        try {
            $work();
            self::fail('Expected current controlled refusal.');
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());
        }
    }

    public function testUnscopedPersonalOriginalAndOwnAvatarAreExplicitlyDeleted(): void
    {
        $s = $this->base;
        $asset = $this->upload(false);
        $settings = $this->core->resources()->accounts->settings($s->owner);
        $this->core
            ->media($this->store)->setAvatar($s->owner, $s->owner->id, $settings->version, $asset->id, $asset->version);
        $receipt = $this->confirm();
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertSame(0, $this->rows('media_asset'));
        self::assertSame(1, $this->store->removes);
    }

    public function testSolePublisherAvatarIsDeletedWithItsPublisherAndOriginal(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $publishingAccounts = $this->core->resources()->accounts;
        $this->core
            ->media($this->store)->setAvatar(
                $s->owner,
                $s->publisher,
                $publishingAccounts->currentVersion($s->owner, $s->publisher)->version,
                $asset->id,
                $asset->version,
            );
        $this->store->failBeforeRemove = true;
        $receipt = $this->confirm();
        self::assertTrue($receipt->cleanupPending);
        self::assertSame(0, $this->rows('publisher'));
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertSame(0, $this->rows('media_asset'));
        self::assertSame(1, $this->store->removes);
    }

    public function testSharedPublisherAvatarSurvivesUploaderErasureAndCanBeReplaced(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $publishingAccounts = $this->core->resources()->accounts;
        $media->setAvatar(
            $s->owner,
            $s->publisher,
            $publishingAccounts->currentVersion($s->owner, $s->publisher)->version,
            $asset->id,
            $asset->version,
        );
        $bob = $s->accounts->active('AvatarCoowner', 'avatar.coowner@example.invalid');
        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publisher', $s->publisher);
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: new OwnershipRole(
                $s->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($bob, $offer->id, $offer->version);
        $receipt = $this->confirm();
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertSame(1, $this->rows('publisher'));
        self::assertSame(1, $this->rows('media_asset'));
        self::assertSame(0, $this->store->removes);
        $bob = $s->accounts->login->password('AvatarCoowner', TestAccounts::PASSWORD, $s->accounts->address);
        self::assertNotNull($media->avatar($bob, $s->publisher));
        $media->setAvatar($bob, $s->publisher, $publishingAccounts->currentVersion($bob, $s->publisher)->version, null);
        self::assertFalse($publishingAccounts->profile($bob, $s->publisher)?->hasAvatar);
    }

    #[DataProvider('mediaScopes')]
    public function testSharedManagedIdentityKeepsPublishingAvatarCustodyAndErasesPrivateAvatarCustody(bool $publisher,
    ): void {
        $s = $this->base;
        $media = $this->core->media($this->store);
        $asset = $media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png() . 'Invented private embedded marker',
            new RightsDeclaration(
                'cleared',
                'LicenseRef-Permission',
                'Private rights holder sentinel',
                'Private usage notes sentinel',
            ),
            $publisher ? $s->publisher : null,
        );
        $accounts = $this->core->resources()->accounts;
        $avatarAccount = $publisher ? $s->publisher : $s->owner->id;
        $media->setAvatar(
            $s->owner,
            $avatarAccount,
            $accounts->currentVersion($s->owner, $avatarAccount)->version,
            $asset->id,
            $asset->version,
        );
        $event = $this->core->resources()->entries->create(
            $s->owner,
            new PublicationDraft(
                $s->publisher,
                'calendify.event',
                'en',
                'Shared event',
                'shared-managed-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'private',
                'published',
                FixedTimeDefinition::date('2026-11-16'),
            ),
        );
        $bob = $s->accounts->active('HumanCoowner', 'human.coowner@example.invalid');
        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publisher', $s->publisher);
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: new OwnershipRole(
                $s->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($bob, $offer->id, $offer->version);
        $owner = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $result = $this->api()->confirm($owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $bob = $s->accounts->login->password('HumanCoowner', TestAccounts::PASSWORD, $s->accounts->address);
        $profile = $accounts->profile($bob, $s->publisher);
        self::assertNotNull($profile);
        self::assertSame('managed', $profile->kind);
        self::assertEquals($s->publisher, $profile->id);
        self::assertNotNull($this->core->resources()->entries->get($bob, $event->id));
        if ($publisher) {
            self::assertTrue($profile->hasAvatar);
            self::assertNotNull($media->avatar($bob, $s->publisher));
            self::assertNull($this->row($asset->id)['uploaded_by']);
            self::assertStringNotContainsString(
                'Invented private embedded marker',
                $media
                    ->original($bob, $asset->id)->content(),
            );
            $rights = json_decode((string) $this->row($asset->id)['rights'], true, flags: \JSON_THROW_ON_ERROR)['data'];
            self::assertArrayNotHasKey('confirmedBy', $rights);
            self::assertSame('Private rights holder sentinel', $rights['rightsHolder']);
            $media->setAvatar($bob, $s->publisher, $profile->version, null);
            self::assertFalse($accounts->profile($bob, $s->publisher)?->hasAvatar);
        } else {
            self::assertFalse($profile->hasAvatar);
            self::assertNull($media->avatar($bob, $s->publisher));
            self::assertSame(0, $this->rows('media_asset'));
            self::assertSame(1, $this->store->removes);
        }
    }

    public function testUnavailableOriginalParticipantRefusesBeforeIntentOrFileEffects(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $without = (new SecurityFactory(
            $s->connection,
            $s->accounts->clock,
            $s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))->accountErasure($s->accounts->hasher, $this->log);
        $this->refused(fn() => $without->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        self::assertSame('ready', $this->row($asset->id)['state']);
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
        self::assertSame(0, $this->store->removes);
    }

    public function testUnresolvedRetainedOriginalCustodyRefusesWithoutLosingIndependentContent(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $other = $s->editor('OtherMediaUser', ['media.use']);
        $this->core
            ->roleAssignments()->assign(
                $s->admin,
                $other->id,
                $s->role('calendify.provider'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
                RoleScope::global(),
            );
        $other = $s->accounts->login->password('OtherMediaUser', TestAccounts::PASSWORD, $s->accounts->address);
        $space = $this->core->resources()->accounts->createManaged($other, 'Independent survivor space');
        $calendar = $this->core->resources()->collections->create(
            $other,
            new PublicationDraft(
                $space->id,
                'calendify.calendar',
                'en',
                'Independent survivor',
                'survivor',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                'private',
                'published',
            ),
        );
        $this->core
            ->media($this->store)->place(
                $other,
                $calendar->id,
                $calendar->version,
                new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Retained image')),
            );
        $this->refused(fn() => $this->confirm(), 'erasure.resource_reconciliation_required');
        self::assertSame(1, $this->rows('media_use'));
        self::assertSame(0, $this->store->removes);
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
    }

    public function testAcceptedPublisherTransferKeepsIndependentCoverAndOriginalAfterUploaderErasure(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $original = $this->row($asset->id);
        $other = $s->editor('RetainedMediaOwner', ['media.use']);
        $this->core
            ->roleAssignments()->assign(
                $s->admin,
                $other->id,
                $s->role('calendify.provider'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.provider')),
                RoleScope::global(),
            );
        $other = $s->accounts->login->password('RetainedMediaOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $space = $this->core->resources()->accounts->createManaged($other, 'Independent retained cover');
        $calendar = $this->core->resources()->collections->create(
            $other,
            new PublicationDraft(
                $space->id,
                'calendify.calendar',
                'en',
                'Independent calendar',
                'retained-cover',
                '{"schema":"urn:calendify:payload:collection-calendar:1","data":{}}',
                'private',
                'published',
            ),
        );
        $media = $this->core->media($this->store);
        $media->place(
            $other,
            $calendar->id,
            $calendar->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Retained cover')),
        );
        $this->refused(fn() => $this->confirm(), 'erasure.resource_reconciliation_required');
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));

        $ownership = $this->core->ownership();
        $target = new OwnershipTarget('publisher', $s->publisher);
        $state = $ownership->state($s->owner, $target);
        $offer = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $other->id,
            'transfer',
            new OwnershipRole(
                $s->role('calendify.publisher_owner'),
                TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
            ),
        );
        $ownership->accept($other, $offer->id, $offer->version);
        $alice = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $other = $s->accounts->login->password('RetainedMediaOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $version = $s->version($calendar->id);
        $receipt = $this->api()->confirm($alice, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame($version, $s->version($calendar->id));
        self::assertNotNull($this->core->resources()->find($other, $calendar->id));
        self::assertSame(1, $this->rows('media_use'));
        self::assertSame(0, $this->store->removes);
        self::assertSame(0, $this->rows('media_deletion_work'));
        $retained = $this->row($asset->id);
        self::assertSame('ready', $retained['state']);
        self::assertNull($retained['uploaded_by']);
        self::assertSame($original['publisher_id'], $retained['publisher_id']);
        self::assertStringNotContainsString(
            'Invented private embedded marker',
            $media
                ->original($other, $asset->id)->content(),
        );
        self::assertEquals([$other->id], $ownership->state($other, $target)->owners);
    }

    public function testPersonalImageSurvivesErasureAndRemainingCalendarManagerCanRemoveAndReplaceIt(): void
    {
        $s = $this->base;
        $asset = $this->upload(false);
        $calendar = $s->calendar(visibility: 'private');
        $media = $this->core->media($this->store);
        $media->place(
            $s->owner,
            $calendar->id,
            $calendar->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Shared calendar image')),
        );
        $bob = $s->accounts->active('SharedImageBob', 'shared.image@example.invalid');
        $ownership = $this->core->ownership();
        $role = new OwnershipRole(
            $s->role('calendify.publisher_owner'),
            TestAccounts::roleVersionFor($s->connection, $s->role('calendify.publisher_owner')),
        );
        $target = new OwnershipTarget('publication', $calendar->id);
        $state = $ownership->state($s->owner, $target);
        $share = $ownership->propose(
            $s->owner,
            $target,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            role: $role,
        );
        $ownership->accept($bob, $share->id, $share->version);
        $alice = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $publisher = new OwnershipTarget('publisher', $s->publisher);
        $state = $ownership->state($alice, $publisher);
        $offer = $ownership->propose(
            $alice,
            $publisher,
            $state->version,
            $state->resourceVersion,
            $bob->id,
            'transfer',
            $role,
        );
        $bob = $s->accounts->login->password('SharedImageBob', TestAccounts::PASSWORD, $s->accounts->address);
        $ownership->accept($bob, $offer->id, $offer->version);
        $alice = $s->accounts->login->password('Owner', TestAccounts::PASSWORD, $s->accounts->address);
        $bob = $s->accounts->login->password('SharedImageBob', TestAccounts::PASSWORD, $s->accounts->address);
        $this->refused(fn() => $media->original($bob, $asset->id), 'resource.not_found');
        $receipt = $this->api()->confirm($alice, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$alice->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $retained = $this->row($asset->id);
        self::assertNull($retained['uploaded_by']);
        self::assertNull($retained['publisher_id']);
        self::assertSame('ready', $retained['state']);
        $this->refused(fn() => $media->original($bob, $asset->id), 'resource.not_found');
        $display = $media->rendition($bob, $calendar->id, 'cover');
        self::assertNotNull($display);
        self::assertStringNotContainsString('Invented private embedded marker', $display->content());
        $removed = $media->removeUse($bob, $calendar->id, $s->version($calendar->id), 'cover', 'en');
        self::assertNull($media->rendition($bob, $calendar->id, 'cover'));
        $replacement = $media->upload(
            $bob,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'LicenseRef-Permission', 'Invented replacement'),
            $s->publisher,
        );
        $placed = $media->place(
            $bob,
            $calendar->id,
            $removed->version,
            new MediaUseInput(
                $replacement->id, $replacement->version, 'cover', new MediaText('en', 'Replacement image'),
            ),
        );
        self::assertNotSame($removed->version, $placed->version);
        self::assertNotNull($media->rendition($bob, $calendar->id, 'cover'));
        self::assertEquals([$bob->id], $ownership->state($bob, $target)->owners);
    }

    #[DataProvider('physicalFailures')]
    public function testPhysicalFailureRetainsMinimalWorkAndRetryIsIdempotent(bool $after): void
    {
        $this->upload();
        if ($after) {
            $this->store->failAfterRemove = true;
        } else {
            $this->store->failBeforeRemove = true;
        }
        $result = $this->confirm();
        self::assertTrue($result->cleanupPending);
        self::assertTrue($result->logRecorded);
        self::assertSame([1, 1, 1],
            [$this->rows('media_asset'), $this->rows('media_deletion_work'), $this->rows('account_cleanup')]);
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        self::assertSame([0, 0, 0],
            [$this->rows('media_asset'), $this->rows('media_deletion_work'), $this->rows('account_cleanup')]);
    }

    public function testUnknownIncomingMediaReferenceRefusesBeforeIntentAndFileEffects(): void
    {
        $s = $this->base;
        $this->upload();
        $s->connection->executeStatement(
            'CREATE TABLE invented_media_dependency(id BIGINT UNSIGNED PRIMARY KEY,asset_id BIGINT UNSIGNED,FOREIGN KEY(asset_id) REFERENCES media_asset(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->refused(fn() => $this->confirm(), 'erasure.resource_reconciliation_required');
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
        self::assertSame(0, $this->store->removes);
        self::assertSame(0, $this->rows('media_deletion_work'));
    }

    public function testChangedPendingKeyAndUnknownWorkChildrenRefuseBeforeFileEffects(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $this->store->failBeforeRemove = true;
        $receipt = $this->confirm();
        self::assertTrue($receipt->cleanupPending);
        $key = $this->row($asset->id)['storage_key'];
        $s->connection->executeStatement('UPDATE media_deletion_work SET storage_key=?', [str_repeat('a', 64)]);
        $this->refused(fn() => $this->api()->cleanup($this->base->owner->id), 'erasure.media_deletion_conflict');
        self::assertSame(0, $this->store->removes);
        $s->connection->executeStatement('UPDATE media_deletion_work SET storage_key=?', [$key]);
        $s->connection->executeStatement(
            'CREATE TABLE invented_work_dependency(id BIGINT UNSIGNED PRIMARY KEY,asset_id BIGINT UNSIGNED,FOREIGN KEY(asset_id) REFERENCES media_deletion_work(asset_id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->refused(fn() => $this->api()->cleanup($this->base->owner->id), 'erasure.media_deletion_conflict');
        self::assertSame(0, $this->store->removes);
        $s->connection->executeStatement('DROP TABLE invented_work_dependency');
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
    }

    public function testSqlFailureKeepsTheOriginalAndExplicitRetryCompletesDeletion(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $s->connection->executeStatement(
            "CREATE TRIGGER invented_media_reservation_failure BEFORE INSERT ON media_deletion_work FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented reservation failure'",
        );
        try {
            $this->confirm();
            self::fail('Injected SQL failure must preserve the original catalogue and bytes.');
        } catch (DatabaseException) {
            self::assertSame('ready', $this->row($asset->id)['state']);
            self::assertSame(0, $this->rows('media_deletion_work'));
            self::assertSame([], $this->log->accounts($s->accounts->clock->now()));
            self::assertSame(0, $this->store->removes);
        } finally {
            $s->connection->executeStatement('DROP TRIGGER invented_media_reservation_failure');
        }
        $result = $this->confirm();
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame(0, $this->rows('media_asset'));
        self::assertSame(1, $this->store->removes);
    }

    public function testRepeatedBaselineAdmissionPreservesPendingDeletionWork(): void
    {
        $s = $this->base;
        $this->upload();
        $this->store->failBeforeRemove = true;
        $receipt = $this->confirm();
        self::assertTrue($receipt->cleanupPending);
        $before = $s->connection->fetchAssociative('SELECT * FROM media_deletion_work');
        InjectedServices::make(SchemaMigrations::class, [$s->connection])->migrate();
        self::assertSame($before, $s->connection->fetchAssociative('SELECT * FROM media_deletion_work'));
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
    }

    public function testExplicitLoggedAccountErasureRemovesRestoredCatalogueAndOriginal(): void
    {
        $s = $this->base;
        $asset = $this->upload();
        $original = $this->row($asset->id);
        $bytes = $this->store->read((string) $original['storage_key'], 100000);
        $owner = $s->accounts->internal($s->owner);
        $publisher = (string) $s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $snapshot = [];
        foreach (
            [
                'account',
                'media_asset',
                'role_assignment',
                'ownership_scope',
                'ownership_member',
                'ownership_grant',
            ] as $table
        ) {
            $where = match ($table) {
                'account' => ' WHERE id IN (' . $owner . ',' . $publisher . ') ORDER BY id',
                'role_assignment', 'ownership_member', 'ownership_grant' => ' WHERE account_id=' . $owner,
                'ownership_scope' => ' WHERE publisher_id IS NULL OR publisher_id IN (' . $owner . ',' . $publisher
                    . ')',
                default => '',
            };
            $snapshot[$table] = $s->connection->fetchAllAssociative('SELECT * FROM ' . $table . $where);
        }
        $receipt = $this->confirm();
        self::assertTrue($this->api()->cleanup($this->base->owner->id));
        foreach ($snapshot as $table => $rows) {
            $binary = array_fill_keys(
                $s->connection->fetchFirstColumn(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND DATA_TYPE IN('binary','varbinary')",
                    [$table],
                ),
                ParameterType::BINARY,
            );
            $generated = array_fill_keys(
                $s->connection->fetchFirstColumn(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COALESCE(GENERATION_EXPRESSION,'')<>''",
                    [$table],
                ),
                true,
            );
            foreach ($rows as $row) {
                $row = array_diff_key($row, $generated);
                $s->connection->insert($table, $row, array_intersect_key($binary, $row));
            }
        }
        $this->store->put((string) $original['storage_key'], $bytes);
        $result = $this->api()->eraseRestored($s->admin, $s->owner->id);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame([0, 0, 0],
            [$this->rows('publisher'), $this->rows('media_asset'), $this->rows('media_deletion_work')]);
        self::assertSame(2, $this->store->removes);
        $this->refused(fn() => $this->store->read((string) $original['storage_key'], 100000),
            'media.original_unavailable');
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->base = new PublicationScenario();
        $s = $this->base;
        $this->core = new CoreFactory($s->connection, $s->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-erasure-delete-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory . '/log');
        $this->store = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory . '/originals'));
        $this->cleanup = $this->core->erasureOriginals($this->store);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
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

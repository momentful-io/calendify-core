<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Dto\MediaAsset;
use Calendify\Core\Api\Media\Dto\MediaAttributionDeclaration;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Value\RequiredAttribution;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Accounts\Clients\ClientLogin;
use Calendify\Core\Module\Accounts\Clients\ClientLoginWorkflow;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\OriginalPrivacyStorageProbe;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\RecordingOperationLogger;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Invented provenance and generated images only, including actual saved erasure/restore. */
final class MediaAttributionTest extends TestCase
{
    private const string PRIVATE = 'Invented unrelated uploader metadata';
    private PublicationScenario $base;
    private CoreFactory $core;
    private OriginalPrivacyStorageProbe $store;
    private ErasureLog $log;
    private RecordingOperationLogger $operationLogs;
    private AccountStateCleanup $cleanup;
    private AuthenticatedAccount $uploader;
    private string $root;

    /** @return iterable<string,array{int,bool,bool}> */
    public static function unsupportedProvenance(): iterable
    {
        yield 'newer Core schema' => [3, false, false];
        yield 'unreviewed extension data' => [1, true, false];
        yield 'review flag cannot bless extension data' => [1, true, true];
    }

    public function testOwnerReviewPreservesLicenceRefreshesUsesAndDoesNotPublishUnreviewedFields(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $event = $this->base->event();
        $media->place(
            $this->base->owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Invented image')),
        );
        $settings = $this->core->resources()->accounts->settings($this->base->owner);
        $media->setAvatar($this->base->owner, $this->base->owner->id, $settings->version, $asset->id, $asset->version);
        $beforeVersion = $this->publicationVersion($event->id);
        $accountVersion = $this->core->resources()->accounts->settings($this->base->owner)->version;
        $before = $media->attribution($this->base->owner, $asset->id);
        self::assertFalse($before->reviewed);
        self::assertTrue($before->mayDeclare);
        self::assertStringNotContainsString(
            self::PRIVATE,
            json_encode($media->publication(null, $event->id), \JSON_THROW_ON_ERROR),
        );
        $saved = $media->update(
            $this->base->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withAttribution(
                new MediaAttributionDeclaration('Required image author', 'https://example.invalid/public-source', true),
            ),
        );
        $review = $media->attribution($this->base->owner, $asset->id);
        self::assertTrue($review->reviewed);
        self::assertSame('import', $review->sourceKind);
        self::assertSame('CC-BY-4.0', $review->originalLicenseCode);
        self::assertNotSame($beforeVersion, $this->publicationVersion($event->id));
        self::assertNotSame($accountVersion, $this->core->resources()->accounts->settings($this->base->owner)->version);
        $images = $media->publication(null, $event->id);
        self::assertNotNull($images);
        self::assertInstanceOf(RequiredAttribution::class, $images[0]->requiredAttribution);
        self::assertSame('Required image author', $images[0]->requiredAttribution->creator);
        self::assertSame('https://example.invalid/public-source', $images[0]->requiredAttribution->sourceUrl);
        self::assertNull($media->avatarView(null, $this->base->owner->id));
        self::assertSame(
            'Required image author',
            $media->avatarView($this->base->owner, $this->base->owner->id)?->requiredAttribution?->creator,
        );
        self::assertSame(
            $saved->version,
            $media->update(
                $this->base->owner,
                $asset->id,
                $saved->version,
                MediaPatch::empty()->withAttribution(
                    new MediaAttributionDeclaration(
                        'Required image author',
                        'https://example.invalid/public-source',
                        true,
                    ),
                ),
            )->version,
        );
        self::assertCount(
            1,
            array_filter(
                $this->operationLogs->events(),
                static fn(array $event): bool => 'media.update' === $event['event'],
            ),
        );
    }

    private function upload(bool $reviewed = false, bool $extension = false, int $schema = 1): MediaAsset
    {
        $asset = $this->core
            ->media($this->store)->upload(
                $this->uploader,
                Identity::create(),
                SyntheticImages::png() . self::PRIVATE,
                new RightsDeclaration('cleared', 'CC-BY-4.0', 'Required survivor credit', 'Declared usage'),
                $this->base->publisher,
            );
        $data = [
            'sourceKind' => 'import',
            'creator' => self::PRIVATE,
            'sourceUrl' => 'https://example.invalid/private-link',
            'originalLicenseCode' => 'CC-BY-4.0',
        ];
        if ($reviewed) {
            $data['reviewedAttribution'] = true;
        }
        if ($extension) {
            $data['extensions'] = [
                'invented.provenance' => [
                    'schema' => 'urn:invented:provenance:1',
                    'data' => ['privateNote' => 'Opaque private extension'],
                ],
            ];
        }
        $this->base->connection->executeStatement(
            'UPDATE media_asset SET provenance=? WHERE public_uuid=?',
            [
                json_encode(['schema' => 'urn:calendify:payload:media-provenance:' . $schema, 'data' => $data],
                    \JSON_THROW_ON_ERROR),
                $asset->id->bytes(),
            ],
            [ParameterType::STRING, ParameterType::BINARY],
        );

        return $asset;
    }

    private function publicationVersion(Identity $id): string
    {
        return (string) $this->base->connection->fetchOne(
            'SELECT version FROM publication WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testEditorUploaderAndAdministratorAreNotGenuineReviewOwners(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        self::assertEquals($asset->id, $media->asset($this->uploader, $asset->id)->id);
        foreach ([$this->uploader, $this->base->admin] as $actor) {
            $this->failure(fn() => $media->attribution($actor, $asset->id), 'resource.not_found');
            $this->failure(
                fn() => $media->update(
                    $actor,
                    $asset->id,
                    $asset->version,
                    MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Claimed credit', '', true)),
                ),
                'resource.not_found',
            );
        }
        self::assertSame($asset->version, $media->asset($this->base->owner, $asset->id)->version);
        self::assertFalse($media->attribution($this->base->owner, $asset->id)->reviewed);
    }

    private function failure(callable $work, string $code): void
    {
        try {
            $work();
        } catch (DomainException|InvalidArgumentException|RuntimeException $failure) {
            self::assertSame($code, $failure->getMessage());

            return;
        }
        self::fail('Expected ' . $code);
    }

    public function testStaleVersionMissingAttestationAndUnsafeSourceRefuseWithoutEffects(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $original = $this->row($asset->id);
        $this->failure(
            fn() => $media->update(
                $this->base->owner,
                $asset->id,
                '9999',
                MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Credit', '', true)),
            ),
            'write.precondition_failed',
        );
        $this->failure(
            fn() => $media->update(
                $this->base->owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Credit', '', false)),
            ),
            'media.attribution_confirmation_required',
        );
        $this->failure(
            fn() => $media->update(
                $this->base->owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withAttribution(
                    new MediaAttributionDeclaration('Credit', 'https://invented:private@example.invalid/image', true),
                ),
            ),
            'media.invalid_attribution',
        );
        self::assertSame($original, $this->row($asset->id));
        self::assertCount(
            0,
            array_filter(
                $this->operationLogs->events(),
                static fn(array $event): bool => 'media.update' === $event['event'],
            ),
        );
        self::assertSame(0, $this->store->removes);
    }

    /** @return array<string,mixed> */
    private function row(Identity $id): array
    {
        return $this->base->connection->fetchAssociative(
            'SELECT * FROM media_asset WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        ) ?: throw new LogicException('synthetic.media_missing');
    }

    public function testRealPublisherClientCanManageMediaButCannotDeclareRetentionPurpose(): void
    {
        $asset = $this->upload();
        $accounts = $this->base->accounts;
        $service = $this->core->serviceAccounts()->create($this->base->admin, 'AttributionWorker');
        $role = $accounts->role(['media.manage']);
        $roleId = Identity::fromBytes(
            (string) $this->base->connection->fetchOne('SELECT public_uuid FROM role WHERE id=?', [$role]),
        );
        $scope = RoleScope::publisher($this->base->publisher);
        $this->core
            ->roleAssignments()->assign(
                $this->base->admin,
                $service,
                $roleId,
                TestAccounts::roleVersionFor($this->base->connection, $roleId),
                $scope,
            );
        $credential = $this->core
            ->clientCredentials(86400)->issue(
                $this->base->admin,
                $service,
                $scope,
                ['media.manage'],
                new DateTimeImmutable('+1 hour'),
            );
        $actor = (new ClientLogin(InjectedServices::make(ClientLoginWorkflow::class, [$this->base->connection]),
            $accounts->limits))->authenticate($credential->secret->reveal(), $accounts->address)->actor;
        $media = $this->core->media($this->store);
        self::assertEquals($asset->id, $media->asset($actor, $asset->id)->id);
        $this->failure(fn() => $media->attribution($actor, $asset->id), 'resource.not_found');
        $this->failure(
            fn() => $media->update(
                $actor,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Claimed credit', '', true)),
            ),
            'resource.not_found',
        );
        self::assertFalse($media->attribution($this->base->owner, $asset->id)->reviewed);
    }

    public function testConsentedNarrowOwnerCanReviewButRetainedEditorGrantCannotAfterTransfer(): void
    {
        $asset = $this->upload();
        $bob = $this->base->editor('CreditEditor', ['media.manage']);
        $carol = $this->base->accounts->active('CreditRecipient', 'credit-recipient@example.invalid');
        $target = new OwnershipTarget('media', $asset->id);
        $ownership = $this->core->ownership();
        $state = $ownership->state($this->base->owner, $target);
        $offer = $ownership->propose($this->base->owner, $target, $state->version, $state->resourceVersion, $bob->id);
        $ownership->accept($bob, $offer->id, $offer->version);
        $bob = $this->base->accounts->login->password(
            'CreditEditor',
            TestAccounts::PASSWORD,
            $this->base->accounts->address,
        );
        $media = $this->core->media($this->store);
        $review = $media->attribution($bob, $asset->id);
        $media->update(
            $bob,
            $asset->id,
            $review->asset->version,
            MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Required image author', '', true)),
        );
        $this->failure(fn() => $ownership->state($bob, new OwnershipTarget('publisher', $this->base->publisher)),
            'resource.not_found');
        $state = $ownership->state($bob, $target);
        $offer = $ownership->propose($bob, $target, $state->version, $state->resourceVersion, $carol->id, 'transfer');
        $ownership->accept($carol, $offer->id, $offer->version);
        $bob = $this->base->accounts->login->password(
            'CreditEditor',
            TestAccounts::PASSWORD,
            $this->base->accounts->address,
        );
        $current = $media->asset($bob, $asset->id);
        $this->failure(
            fn() => $media->update(
                $bob,
                $asset->id,
                $current->version,
                MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Cached owner claim', '', true)),
            ),
            'resource.not_found',
        );
        self::assertSame('Required image author', $media->attribution($this->base->owner, $asset->id)->creator);
    }

    #[DataProvider('unsupportedProvenance')]
    public function testUnknownOrExtensionProvenanceRefusesReviewAndRetainsEveryStoredField(
        int $schema,
        bool $extension,
        bool $reviewed,
    ): void {
        $asset = $this->upload($reviewed, $extension, $schema);
        $before = $this->row($asset->id);
        $media = $this->core->media($this->store);
        if ($extension) {
            $review = $media->attribution($this->base->owner, $asset->id);
            self::assertFalse($review->mayDeclare);
            self::assertStringNotContainsString('Opaque private extension', json_encode($review, \JSON_THROW_ON_ERROR));
        } else {
            $this->failure(fn() => $media->attribution($this->base->owner, $asset->id), 'media.unsupported_payload');
        }
        $this->failure(
            fn() => $media->update(
                $this->base->owner,
                $asset->id,
                $asset->version,
                MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Credit', '', true)),
            ),
            $extension ? 'media.provenance_extension_reconciliation_required' : 'media.unsupported_payload',
        );
        self::assertSame($before, $this->row($asset->id));
        $this->failure(fn() => $this->erase(),
            $extension ? 'erasure.provenance_reconciliation_required' : 'media.unsupported_payload');
        self::assertSame([], $this->log->accounts($this->base->accounts->clock->now()));
        self::assertNotFalse(
            $this->base->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->uploader->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    private function erase(): AccountErasureResult
    {
        return $this->api()->confirm($this->uploader, TestAccounts::PASSWORD, $this->base->accounts->address);
    }

    private function api(): AccountErasure
    {
        return (new SecurityFactory(
            $this->base->connection,
            $this->base->accounts->clock,
            $this->base->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))->accountErasure($this->base->accounts->hasher, $this->log, [$this->cleanup]);
    }

    public function testReviewedRichOriginalSurvivesSingleConfirmedUploaderErasureWithNecessaryAttribution(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $event = $this->base->event();
        $media->place(
            $this->base->owner,
            $event->id,
            $event->version,
            new MediaUseInput($asset->id, $asset->version, 'cover', new MediaText('en', 'Invented image')),
        );
        $api = $this->api();
        $media->update(
            $this->base->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withAttribution(
                new MediaAttributionDeclaration('Required image author', 'https://example.invalid/public-source', true),
            ),
        );
        $receipt = $this->erase();
        self::assertFalse(
            $this->base->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->uploader->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertTrue($receipt->logRecorded);
        self::assertTrue($api->cleanup($this->uploader->id));
        $current = $this->row($asset->id);
        self::assertNull($current['uploaded_by']);
        self::assertStringNotContainsString((string) $this->uploader->id, (string) $current['rights']);
        self::assertStringNotContainsString(self::PRIVATE, (string) $current['provenance']);
        self::assertStringNotContainsString(self::PRIVATE, $media->original($this->base->owner, $asset->id)->content());
        $attribution = $this->publicAttribution($event->id);
        self::assertSame('Required image author', $attribution->creator);
        self::assertSame('CC-BY-4.0', $attribution->originalLicenseCode);
    }

    private function publicAttribution(Identity $publication): RequiredAttribution
    {
        $images = $this->core->media($this->store)->publication(null, $publication);
        if (null === $images || [] === $images || null === $images[0]->requiredAttribution) {
            throw new LogicException('synthetic.required_attribution_missing');
        }

        return $images[0]->requiredAttribution;
    }

    public function testExplicitLoggedAccountErasureAfterConsistentRestorePreservesNecessaryAttribution(): void
    {
        $asset = $this->upload();
        $media = $this->core->media($this->store);
        $media->update(
            $this->base->owner,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withAttribution(new MediaAttributionDeclaration('Required image author', '', true)),
        );
        $before = $this->row($asset->id);
        $account = $this->base->connection->fetchAssociative(
            'SELECT * FROM account WHERE public_uuid=?',
            [$this->uploader->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($account);
        $bytes = $this->store->read((string) $before['storage_key'], 100000);
        self::assertTrue($this->erase()->logRecorded);
        self::assertTrue($this->api()->cleanup($this->uploader->id));
        $current = $this->row($asset->id);
        $this->store->remove((string) $current['storage_key']);
        $this->base->connection->insert('account', $account, ['public_uuid' => ParameterType::BINARY]);
        $fields = $before;
        unset($fields['id']);
        $this->base->connection->update(
            'media_asset',
            $fields,
            ['id' => $before['id']],
            ['public_uuid' => ParameterType::BINARY, 'sha256' => ParameterType::BINARY],
        );
        $this->store->put((string) $before['storage_key'], $bytes);
        $result = $this->api()->eraseRestored($this->base->admin, $this->uploader->id);
        self::assertTrue($result->logRecorded);
        self::assertTrue($this->api()->cleanup($this->uploader->id));
        self::assertFalse(
            $this->base->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$this->uploader->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame('Required image author', $media->attribution($this->base->owner, $asset->id)->creator);
        self::assertStringNotContainsString(self::PRIVATE, $media->original($this->base->owner, $asset->id)->content());
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->operationLogs = new RecordingOperationLogger();
        $this->base = new PublicationScenario($this->operationLogs);
        $this->core = new CoreFactory($this->base->connection, $this->base->accounts->clock);
        $this->uploader = $this->base->editor('CreditUploader', ['media.manage']);
        $this->root = sys_get_temp_dir() . '/calendify-attribution-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->root . '/erasure-log');
        $this->store = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->root . '/originals'));
        $this->cleanup = $this->core->erasureOriginals($this->store);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
        }
        if (isset($this->root) && is_dir($this->root)) {
            foreach (
                new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST,
                ) as $entry
            ) {
                $entry->isLink() || !$entry->isDir() ? unlink($entry->getPathname()) : rmdir($entry->getPathname());
            }
            rmdir($this->root);
        }
    }
}

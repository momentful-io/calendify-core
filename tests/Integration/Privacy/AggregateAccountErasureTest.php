<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\Media\Configuration\MediaPolicy;
use Calendify\Core\Api\Media\Dto\MediaPatch;
use Calendify\Core\Api\Media\Dto\MediaText;
use Calendify\Core\Api\Media\Dto\MediaUseInput;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Module\Media\Image\ImageProcessor;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureAdministration;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Module\Privacy\Media\ErasureOriginalCleanup;
use Calendify\Core\Module\Privacy\Persistence\AccountCleanupQueries;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\OriginalPrivacyStorageProbe;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

final class AggregateAccountErasureTest extends TestCase
{
    private PublicationScenario $scenario;
    private string $directory;

    /** @return iterable<string,array{bool}> */
    public static function originalRemovalFailures(): iterable
    {
        yield 'normal cleanup' => [false];
        yield 'retry a failed original removal' => [true];
    }

    public function testCommittedErasureLogsOnlyUuidAndTimeThenRunsDurableExternalCleanup(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $connection = $this->scenario->connection;
        $log = new ErasureLog($this->directory);
        $participant = new class ($connection, $log, $this->scenario->accounts->clock) implements AccountStateCleanup {
            public bool $called = false;

            public function __construct(
                private Connection $connection,
                private ErasureLog $log,
                private ClockInterface $clock,
            ) {}

            public function key(): string
            {
                return 'example.cleanup.1';
            }

            public function assertReady(): void {}

            public function erase(Identity $account, int $limit): bool
            {
                TestCase::assertFalse($this->connection->isTransactionActive());
                TestCase::assertFalse(
                    $this->connection->fetchOne(
                        'SELECT id FROM account WHERE public_uuid=?',
                        [$account->bytes()],
                        [ParameterType::BINARY],
                    ),
                );
                TestCase::assertArrayHasKey((string) $account, $this->log->accounts($this->clock->now()));
                TestCase::assertSame(['example.cleanup.1'],
                    (new AccountCleanupQueries($this->connection))->participants($account));
                $this->called = true;

                return false;
            }
        };
        $api = $this->api([$participant]);
        $result = $api->confirm($actor, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertTrue($result->cleanupPending);
        self::assertTrue($participant->called);
        self::assertSame([(string) $actor->id], array_keys($log->accounts($this->scenario->accounts->clock->now())));
        self::assertSame([(string) $actor->id],
            array_map(strval(...), (new AccountCleanupQueries($connection))->pending(10)));
    }

    /** @param list<AccountStateCleanup> $participants */
    private function api(array $participants = [], ?LoggerInterface $logger = null): AccountErasure
    {
        $accounts = $this->scenario->accounts;

        return InjectedServices::make(
            AccountErasure::class,
            [
                $this->scenario->connection,
                $accounts->hasher,
                $accounts->clock,
                $accounts->limits,
                new ErasureLog($this->directory),
                $logger ?? new NullLogger(),
                $participants,
            ],
        );
    }

    public function testRollbackLeavesAccountAndDoesNotRecordSuccessfulErasure(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $connection = $this->scenario->connection;
        $connection->executeStatement(
            "CREATE TRIGGER synthetic_refuse_account_delete BEFORE DELETE ON account FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.rollback'",
        );
        try {
            try {
                $this->api()->confirm($actor, TestAccounts::PASSWORD, $this->scenario->accounts->address);
                self::fail('Expected database rollback');
            } catch (Exception) {
                self::assertSame(
                    'active',
                    $connection->fetchOne(
                        'SELECT state FROM account WHERE public_uuid=?',
                        [$actor->id->bytes()],
                        [ParameterType::BINARY],
                    ),
                );
                $internal = $this->scenario->accounts->internal($actor);
                self::assertTrue(
                    InjectedServices::make(OwnershipQueries::class, [$connection])->publisherOwner($internal, $internal),
                );
                self::assertSame([], (new AccountCleanupQueries($connection))->pending(10));
                self::assertFileDoesNotExist($this->directory . '/erasure.jsonl');
            }
        } finally {
            $connection->executeStatement('DROP TRIGGER synthetic_refuse_account_delete');
        }
    }

    public function testFailedExternalLogDoesNotUndoErasureAndIsSurfacedToCallerAndOperator(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        file_put_contents($this->directory . '/untouched', 'unchanged');
        symlink($this->directory . '/untouched', $this->directory . '/erasure.jsonl');
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed,string|Stringable,array<string,mixed>}> */
            public array $events = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->events[] = [$level, $message, $context];
            }
        };
        $result = $this
            ->api(logger: $logger)->confirm($actor, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertFalse($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse(
            $this->scenario->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame([['error', 'erasure.committed_log_write_failed', []]], $logger->events);
        self::assertSame('unchanged', file_get_contents($this->directory . '/untouched'));
    }

    public function testFailedReauthenticationCreatesNeitherCleanupNorSuccessLog(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        try {
            $this->api()->confirm($actor, 'incorrect', $this->scenario->accounts->address);
            self::fail('Expected refused reauthentication');
        } catch (DomainException $failure) {
            self::assertSame('account.reauthentication_failed', $failure->getMessage());
        }
        self::assertFileDoesNotExist($this->directory . '/erasure.jsonl');
        self::assertSame([], (new AccountCleanupQueries($this->scenario->connection))->pending(10));
    }

    public function testSyntheticRestoreIsReadOnlyUntilAdministratorSelectsDeactivateOrErase(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $connection = $this->scenario->connection;
        $snapshot = $connection->fetchAssociative(
            'SELECT * FROM account WHERE public_uuid=?',
            [$actor->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($snapshot);
        $erasure = $this->api();
        $erasure->confirm($actor, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        // Restore only this invented account row; the newest external log is deliberately retained.
        $connection->insert(
            'account',
            $snapshot,
            [
                'public_uuid' => ParameterType::BINARY,
                'username_key' => ParameterType::BINARY,
                'email_key' => ParameterType::BINARY,
            ],
        );
        $administration = InjectedServices::make(
            ErasureAdministration::class,
            [$connection, $this->scenario->accounts->clock, new ErasureLog($this->directory), $erasure],
        );
        self::assertSame(
            [['account' => (string) $actor->id, 'state' => 'active', 'erasedAt' => '2026-10-25T12:00:00.000000Z']],
            $administration->check($this->scenario->admin),
        );
        self::assertSame(
            $snapshot,
            $connection->fetchAssociative(
                'SELECT * FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $administration->deactivate($this->scenario->admin, $actor->id);
        self::assertSame(
            'blocked',
            $connection->fetchOne(
                'SELECT state FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        $result = $administration->erase($this->scenario->admin, $actor->id);
        self::assertTrue($result->logRecorded);
        self::assertSame([], $administration->check($this->scenario->admin));
        self::assertFalse(
            $connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testZeroRetentionDoesNotClaimAPersistedLogOrAWriteFailure(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $accounts = $this->scenario->accounts;
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $events = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->events[] = (string) $message;
            }
        };
        $api = InjectedServices::make(
            AccountErasure::class,
            [
                $this->scenario->connection,
                $accounts->hasher,
                $accounts->clock,
                $accounts->limits,
                new ErasureLog($this->directory, 0),
                $logger,
            ],
        );
        $result = $api->confirm($actor, TestAccounts::PASSWORD, $accounts->address);
        self::assertNull($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame([], $logger->events);
        self::assertFileDoesNotExist($this->directory . '/erasure.jsonl');
        self::assertFalse(
            $this->scenario->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$actor->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    public function testErasureAdvancesPastAFullPageOfSharedRunsAndRemovesOnlyTheOrphan(): void
    {
        $actor = $this->scenario->accounts->active('Alice', 'alice@example.invalid');
        $connection = $this->scenario->connection;
        $account = $this->scenario->accounts->internal($actor);
        $other = $this->scenario->accounts->internal($this->scenario->owner);
        $calendar = $this->scenario->calendar();
        for ($index = 0; $index < 102; ++$index) {
            $connection->insert('collection_run', [
                'public_uuid' => Identity::create()->bytes(),
                'collection_id' => $this->scenario->internal($calendar->id),
                'created_by' => $account,
                'anchor_date' => '2026-11-01',
                'timezone' => 'UTC',
                'created_at' => '2026-11-01 00:00:00',
            ], ['public_uuid' => ParameterType::BINARY]);
            $run = (string) $connection->lastInsertId();
            $connection->insert('ownership_scope', ['collection_run_id' => $run, 'resolved' => 1]);
            $scope = (string) $connection->lastInsertId();
            if ($index < 101) {
                $connection->insert('ownership_member', ['scope_id' => $scope, 'account_id' => $other]);
                $connection->insert('collection_subscription', [
                    'run_id' => $run,
                    'account_id' => $other,
                    'state' => 'active',
                    'role_key' => 'participant',
                    'notifications' => 1,
                ]);
            }
        }
        $subscriptions = $connection->fetchAllAssociative('SELECT * FROM collection_subscription ORDER BY id');
        self::assertSame(
            0,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM publication WHERE publisher_id=?', [$account]),
        );
        self::assertSame(
            1,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_member m JOIN ownership_scope s ON s.id=m.scope_id WHERE m.account_id=? AND s.publisher_id=?',
                [$account, $account],
            ),
        );
        $owners = $connection->fetchAllAssociative(
            'SELECT * FROM ownership_member WHERE account_id<>? ORDER BY scope_id,account_id',
            [$account],
        );
        $result = $this->api()->confirm($actor, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertSame(101, (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_run'));
        self::assertSame(
            0,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM collection_run WHERE created_by IS NOT NULL'),
        );
        self::assertSame(
            $subscriptions,
            $connection->fetchAllAssociative('SELECT * FROM collection_subscription ORDER BY id'),
        );
        self::assertSame(
            $owners,
            $connection->fetchAllAssociative('SELECT * FROM ownership_member ORDER BY scope_id,account_id'),
        );
        self::assertFalse($connection->fetchOne('SELECT id FROM account WHERE id=?', [$account]));
    }

    public function testErasureRemovesASolelyOwnedSpaceAndKeepsSharedContentAndItsOtherOwner(): void
    {
        $s = $this->scenario;
        $sole = $s->event('sole-owned');
        $sharedPublisher = InjectedServices::make(Accounts::class, [$s->connection, $s->accounts->clock])
            ->createManaged($s->owner, 'Shared space')->id;
        $shared = $s->publications->create(
            $s->owner,
            new PublicationDraft(
                $sharedPublisher,
                'calendify.event',
                'en',
                'Shared event',
                'shared-event',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-01'),
            ),
        )->id;
        $other = $s->accounts->active('Coowner', 'coowner@example.invalid');
        $scope = $s->connection->fetchOne(
            'SELECT s.id FROM ownership_scope s JOIN account p ON p.id=s.publisher_id WHERE p.public_uuid=?',
            [$sharedPublisher->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert(
            'ownership_member',
            ['scope_id' => $scope, 'account_id' => $s->accounts->internal($other)],
        );
        $before = $s->connection->fetchAssociative(
            'SELECT p.public_uuid,p.version,p.state,p.visibility FROM publication p WHERE p.public_uuid=?',
            [$shared->bytes()],
            [ParameterType::BINARY],
        );
        $result = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM publication WHERE public_uuid=?',
                [$sole->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->publisher->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            $before,
            $s->connection->fetchAssociative(
                'SELECT p.public_uuid,p.version,p.state,p.visibility FROM publication p WHERE p.public_uuid=?',
                [$shared->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            1,
            (int) $s->connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_member WHERE scope_id=? AND account_id=?',
                [$scope, $s->accounts->internal($other)],
            ),
        );
        self::assertSame(
            1,
            (int) $s->connection->fetchOne('SELECT COUNT(*) FROM ownership_member WHERE scope_id=?', [$scope]),
        );
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
    }

    #[DataProvider('originalRemovalFailures')]
    public function testErasureDeletesUnusedOriginalsAndPreservesAnOriginalUsedBySharedContent(bool $failRemoval): void
    {
        $s = $this->scenario;
        $policy = new MediaPolicy();
        $storage = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory . '/originals'));
        $media = (new CoreServices($s->connection, $s->accounts->clock))->media($storage, $policy);
        $sole = $media->upload($s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $retained = $media->upload(
            $s->owner,
            Identity::create(),
            SyntheticImages::png(),
            new RightsDeclaration('cleared', 'CC0', 'Synthetic organisation'),
        );
        $event = $s->event('shared-media-event');
        $other = $s->accounts->active('Coowner', 'coowner@example.invalid');
        $scope = $s->connection->fetchOne(
            'SELECT s.id FROM ownership_scope s JOIN account p ON p.id=s.publisher_id WHERE p.public_uuid=?',
            [$s->publisher->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert(
            'ownership_member',
            ['scope_id' => $scope, 'account_id' => $s->accounts->internal($other)],
        );
        $media->place(
            $s->owner,
            $event->id,
            $event->version,
            new MediaUseInput($retained->id, $retained->version, 'cover', new MediaText('en')),
        );
        $key = static fn(Identity $id): string => (string) $s->connection->fetchOne(
            'SELECT storage_key FROM media_asset WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
        $soleKey = $key($sole->id);
        $retainedKey = $key($retained->id);
        $beforeRights = json_decode(
            (string) $s->connection->fetchOne(
                'SELECT rights FROM media_asset WHERE public_uuid=?',
                [$retained->id->bytes()],
                [ParameterType::BINARY],
            ),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame((string) $s->owner->id, $beforeRights['data']['confirmedBy']);
        $cleanup = InjectedServices::make(
            ErasureOriginalCleanup::class,
            [$s->connection, $s->accounts->clock, $storage, new ImageProcessor($policy), $policy],
        );
        $api = $this->api([$cleanup]);
        $storage->failBeforeRemove = $failRemoval;
        $result = $api->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertSame($failRemoval, $result->cleanupPending);
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM account WHERE public_uuid=?',
                [$s->owner->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        if ($failRemoval) {
            self::assertSame(
                'deleting',
                $s->connection->fetchOne(
                    'SELECT state FROM media_asset WHERE public_uuid=?',
                    [$sole->id->bytes()],
                    [ParameterType::BINARY],
                ),
            );
            self::assertTrue($api->cleanup($s->owner->id));
        }
        self::assertFalse(
            $s->connection->fetchOne(
                'SELECT id FROM media_asset WHERE public_uuid=?',
                [$sole->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame(
            'ready',
            $s->connection->fetchOne(
                'SELECT state FROM media_asset WHERE public_uuid=?',
                [$retained->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertFileDoesNotExist($this->directory . '/originals/' . $soleKey);
        self::assertFileExists($this->directory . '/originals/' . $retainedKey);
        $afterRights = json_decode(
            (string) $s->connection->fetchOne(
                'SELECT rights FROM media_asset WHERE public_uuid=?',
                [$retained->id->bytes()],
                [ParameterType::BINARY],
            ),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertArrayNotHasKey('confirmedBy', $afterRights['data']);
        self::assertSame('cleared', $afterRights['data']['status']);
        self::assertSame(
            1,
            (int) $s->connection->fetchOne(
                'SELECT COUNT(*) FROM media_use WHERE asset_id=(SELECT id FROM media_asset WHERE public_uuid=?)',
                [$retained->id->bytes()],
                [ParameterType::BINARY],
            ),
        );
        self::assertSame([], (new AccountCleanupQueries($s->connection))->pending(10));
    }

    public function testErasureClearsItsRightsConfirmationOnAnotherOwnersUploadWithoutChangingTheOriginal(): void
    {
        $s = $this->scenario;
        $storage = new OriginalPrivacyStorageProbe(new LocalOriginalStorage($this->directory . '/originals'));
        $media = (new CoreServices($s->connection, $s->accounts->clock))->media($storage);
        $asset = $media->upload($s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $subject = $s->accounts->active('Reviewer', 'reviewer@example.invalid');
        $s->accounts->grant($subject, $s->accounts->role(['media.manage']));
        $scope = $s->connection->fetchOne(
            'SELECT s.id FROM ownership_scope s JOIN media_asset a ON a.id=s.media_asset_id WHERE a.public_uuid=?',
            [$asset->id->bytes()],
            [ParameterType::BINARY],
        );
        $s->connection->insert(
            'ownership_member',
            ['scope_id' => $scope, 'account_id' => $s->accounts->internal($subject)],
        );
        $media->update(
            $subject,
            $asset->id,
            $asset->version,
            MediaPatch::empty()->withRights(new RightsDeclaration('cleared', 'CC0', 'Synthetic organisation')),
        );
        $key = (string) $s->connection->fetchOne(
            'SELECT storage_key FROM media_asset WHERE public_uuid=?',
            [$asset->id->bytes()],
            [ParameterType::BINARY],
        );
        $digest = hash_file('sha256', $this->directory . '/originals/' . $key);
        $result = $this->api()->confirm($subject, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        $row = $s->connection->fetchAssociative(
            'SELECT state,rights,uploaded_by FROM media_asset WHERE public_uuid=?',
            [$asset->id->bytes()],
            [ParameterType::BINARY],
        );
        self::assertIsArray($row);
        self::assertSame('ready', $row['state']);
        self::assertSame($s->accounts->internal($s->owner), (string) $row['uploaded_by']);
        $rights = json_decode((string) $row['rights'], true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('confirmedBy', $rights['data']);
        self::assertSame('cleared', $rights['data']['status']);
        self::assertSame($digest, hash_file('sha256', $this->directory . '/originals/' . $key));
        self::assertSame(0, $storage->removes);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->directory = sys_get_temp_dir() . '/calendify-test-erasure-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->scenario)) {
            $this->scenario->connection->close();
        }
        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
    }
}

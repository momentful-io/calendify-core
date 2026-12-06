<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Media\Value\RightsDeclaration;
use Calendify\Core\Api\Publishing\Dto\PublicationDraft;
use Calendify\Core\Api\Temporal\Value\Definition\FixedTimeDefinition;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Integration\Contract\IdentityAccess\AccountStateCleanup;
use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Media\SyntheticImages;
use Calendify\Core\Tests\Fixtures\Privacy\RecordingAccountCleanup;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\ParameterType;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Current confirmation guards replace obsolete public-preview/witness-only checks. */
final class ErasureConfirmationGuardsTest extends TestCase
{
    private PublicationScenario $scenario;
    private CoreFactory $core;
    private ErasureLog $log;
    private string $directory;

    public function testCurrentAccountGuardPrecedesPrivateHostStateAccess(): void
    {
        $participant = new RecordingAccountCleanup();
        $stale = new AuthenticatedAccount($this->scenario->owner->id, '999');
        try {
            $this->api([$participant])->confirm($stale, TestAccounts::PASSWORD, $this->scenario->accounts->address);
            self::fail('Stale authority must not enter host state.');
        } catch (AuthenticationDenied) {
            self::assertSame(0, $participant->checks);
            self::assertSame(0, $participant->erases);
            self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
        }
    }

    /** @param list<AccountStateCleanup> $cleanup */
    private function api(array $cleanup = [], ?Connection $connection = null): AccountErasureInterface
    {
        $s = $this->scenario;

        return (new SecurityFactory(
            $connection ?? $s->connection,
            $s->accounts->clock,
            $s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($s->accounts->hasher, $this->log, $cleanup);
    }

    public function testUnavailablePrivateStateRefusesBeforeIntentAndPrivateSqlRemoval(): void
    {
        $participant = new RecordingAccountCleanup();
        $participant->ready = false;
        try {
            $this
                ->api([$participant])->confirm(
                    $this->scenario->owner,
                    TestAccounts::PASSWORD,
                    $this->scenario->accounts->address,
                );
            self::fail('An unavailable installed participant must refuse.');
        } catch (RuntimeException $failure) {
            self::assertSame('synthetic.unmanaged_private_state', $failure->getMessage());
            self::assertSame(0, $participant->erases);
            self::assertSame(0, count($this->log->accounts($this->scenario->accounts->clock->now())));
            self::assertSame(0, (int) $this->scenario->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
            self::assertEquals(
                $this->scenario->owner->id,
                $this->core->resources()->accounts->current($this->scenario->owner)->id,
            );
        }
    }

    public function testInstalledParticipantsCompleteAfterCommitWithoutResourceChoices(): void
    {
        $first = new RecordingAccountCleanup('synthetic.z.1');
        $second = new RecordingAccountCleanup('synthetic.a.1');
        $api = $this->api([$first, $second]);
        $receipt = $api->confirm($this->scenario->owner, TestAccounts::PASSWORD, $this->scenario->accounts->address);
        self::assertSame([],
            $this->scenario->connection->fetchFirstColumn(
                'SELECT participant_key FROM account_cleanup ORDER BY participant_key',
            ));
        self::assertSame(1, $first->checks);
        self::assertSame(1, $second->checks);
        self::assertFalse($receipt->cleanupPending);
        self::assertSame(1, $first->erases);
        self::assertSame(1, $second->erases);
        self::assertEquals($this->scenario->owner->id, $first->lastErased);
    }

    public function testDuplicateCleanupRegistrationCannotHideAnInstalledParticipant(): void
    {
        $this->expectExceptionMessage('erasure.invalid_cleanup_registration');
        $this->api([new RecordingAccountCleanup(), new RecordingAccountCleanup()]);
    }

    public function testConfirmationFencesNewMediaPlacementUntilPrivateSqlCommits(): void
    {
        $s = $this->scenario;
        $store = new LocalOriginalStorage($this->directory . '/media');
        $asset = $this->core
            ->media($store)->upload($s->owner, Identity::create(), SyntheticImages::png(), new RightsDeclaration());
        $otherOwner = $s->accounts->active('ForeignOwner', 'foreign-fence-owner@example.invalid');
        $this->core
            ->roleAssignments()->assign(
                $s->admin,
                $otherOwner->id,
                $s->role('calendify.provider'),
                $s->accounts->roleVersion($s->role('calendify.provider')),
                RoleScope::global(),
            );
        $otherOwner = $s->accounts->login->password('ForeignOwner', TestAccounts::PASSWORD, $s->accounts->address);
        $space = $this->core->resources()->accounts->createManaged($otherOwner, 'Independent placement space');
        $event = $this->core->resources()->entries->create(
            $otherOwner,
            new PublicationDraft(
                $space->id,
                'calendify.event',
                'en',
                'Independent placement target',
                'independent-placement-target',
                '{"schema":"urn:calendify:payload:content-event:1","data":{}}',
                'public',
                'published',
                FixedTimeDefinition::date('2026-11-05'),
            ),
        );
        $other = SyntheticDatabase::connect();
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $placement = [
            'public_uuid' => Identity::create()->bytes(),
            'publication_id' => $s->internal($event->id),
            'asset_id' => $other->fetchOne('SELECT id FROM media_asset'),
            'slot_key' => 'cover',
            'locale' => 'en',
        ];
        $entered = $blocked = false;
        $gate = new InstallationQueryGate(static function () use ($other, $placement, &$entered, &$blocked): void {
            $entered = true;
            try {
                $other->insert('media_use', $placement, ['public_uuid' => ParameterType::BINARY]);
                self::fail('A placement on an independent surviving publication crossed the original lock.');
            } catch (RetryableException) {
                $blocked = true;
            }
        }, 'FROM media_asset WHERE id=?', contains: true);
        $connection = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $api = $this->api([(new CoreFactory($connection, $s->accounts->clock))->erasureOriginals($store)],
                connection: $connection);
            $receipt = $api->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
            self::assertTrue($entered, 'The current locked original boundary was not reached.');
            self::assertTrue($blocked);
            self::assertSame(0, (int) $other->fetchOne('SELECT COUNT(*) FROM media_use'));
            self::assertFalse($receipt->cleanupPending);
            self::assertNotNull($this->core->resources()->find($otherOwner, $event->id));
        } finally {
            $connection->close();
            $other->close();
        }
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 using the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->scenario = new PublicationScenario();
        $this->core = new CoreFactory($this->scenario->connection, $this->scenario->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-confirmation-guards-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory . '/log');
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
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->directory);
        }
    }
}

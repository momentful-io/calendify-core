<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\AccountErasureInterface;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\Exception as DatabaseException;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

/** Single confirmation and atomic SQL with an external postcommit log, using invented data only. */
final class ErasureAutomaticConfirmationTest extends TestCase
{
    private PublicationScenario $s;
    private CoreFactory $core;
    private ErasureLog $log;
    private AccountErasureInterface $erasure;
    private string $directory;

    public function testSingleConfirmationDeletesTheCurrentCanonicalCycleAndLogsOnlyAfterCommit(): void
    {
        $event = $this->s->event();
        $calendar = $this->s->calendar();
        // Invented existing canonical-cycle footprint exercises the actual grouped deletion guards.
        $this->s->connection->executeStatement(
            'UPDATE content SET canonical_schedule_id=? WHERE id=?',
            [$this->s->internal($calendar->id), $this->s->internal($event->id)],
        );
        $this->s->connection->executeStatement(
            'UPDATE collection SET context_content_id=? WHERE id=?',
            [$this->s->internal($event->id), $this->s->internal($calendar->id)],
        );
        $receipt = $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertArrayHasKey((string) $this->s->owner->id, $this->log->accounts($this->s->accounts->clock->now()));
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame($this->s->admin->id, $this->core->resources()->accounts->current($this->s->admin)->id);
    }

    public function testMoreThanOneThousandActionsRollBackTogetherAndCanBeRetriedWithoutReplay(): void
    {
        for ($index = 0; $index < 1001; ++$index) {
            $this->s->event('automatic-confirmation-' . $index, 'private');
        }
        $this->s->connection->executeStatement(
            "CREATE TRIGGER synthetic_erasure_interrupt BEFORE DELETE ON publication FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic.erasure_interrupt'",
        );
        try {
            $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address);
            self::fail('The injected SQL failure did not interrupt confirmation.');
        } catch (DatabaseException $failure) {
            self::assertStringContainsString('synthetic.erasure_interrupt', $failure->getMessage());
        }
        self::assertSame([], $this->log->accounts($this->s->accounts->clock->now()));
        self::assertSame(1001, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(
            1001,
            (int) $this->s->connection->fetchOne(
                'SELECT COUNT(*) FROM ownership_scope WHERE publication_id IS NOT NULL',
            ),
        );
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame($this->s->owner->id, $this->core->resources()->accounts->current($this->s->owner)->id);
        $this->s->connection->executeStatement('DROP TRIGGER synthetic_erasure_interrupt');
        $result = $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address);
        self::assertFalse($result->cleanupPending);
        self::assertTrue($result->logRecorded);
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(0, (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame($this->s->admin->id, $this->core->resources()->accounts->current($this->s->admin)->id);
    }

    public function testSingleConfirmationRequiresCurrentProofAndIncludesContentAddedBeforeConfirmation(): void
    {
        $this->s->event();
        $this->refused(
            fn() => $this->erasure->confirm($this->s->owner, 'synthetic wrong password', $this->s->accounts->address),
            'account.reauthentication_failed',
        );
        self::assertSame(0, count($this->log->accounts($this->s->accounts->clock->now())));
        self::assertSame([], $this->log->accounts($this->s->accounts->clock->now()));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        $this->s->event('later-current-event');
        $receipt = $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address);
        self::assertArrayHasKey((string) $this->s->owner->id, $this->log->accounts($this->s->accounts->clock->now()));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
    }

    private function refused(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('The account confirmation operation must refuse.');
        } catch (DomainException|RuntimeException $failure) {
            self::assertSame($message, $failure->getMessage());
        }
    }

    public function testSingleConfirmationCannotEraseTheLastAdministratorOrWriteASuccessLog(): void
    {
        $this->refused(
            fn() => $this->erasure->confirm($this->s->admin, TestAccounts::PASSWORD, $this->s->accounts->address),
            'roles.last_administrator',
        );
        self::assertSame(0, count($this->log->accounts($this->s->accounts->clock->now())));
        self::assertSame($this->s->admin->id, $this->core->resources()->accounts->current($this->s->admin)->id);
    }

    public function testSingleConfirmationIncludesEveryOwnedPublisherAcrossLockPages(): void
    {
        for ($index = 0; $index < 51; ++$index) {
            $this->core->resources()->accounts->createManaged($this->s->owner, 'Invented deletion space ' . $index);
        }
        $receipt = $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address);
        self::assertSame([(string) $this->s->owner->id],
            array_keys($this->log->accounts($this->s->accounts->clock->now())));
        self::assertSame(0, (int) $this->s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertSame([$this->s->admin->id->bytes()],
            $this->s->connection->fetchFirstColumn(
                'SELECT a.public_uuid FROM ownership_scope s JOIN account a ON a.id=s.publisher_id',
            ));
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($receipt->logRecorded);
        self::assertSame($this->s->admin->id, $this->core->resources()->accounts->current($this->s->admin)->id);
    }

    public function testUnknownChildOwnershipPreservesAccountAndContentWithoutASuccessLog(): void
    {
        $event = $this->s->event();
        // Invented incomplete upgrade state must not be repaired by inferring ownership from grants.
        $this->s->connection->executeStatement(
            'DELETE FROM ownership_scope WHERE publication_id=?',
            [$this->s->internal($event->id)],
        );
        $this->refused(
            fn() => $this->erasure->confirm($this->s->owner, TestAccounts::PASSWORD, $this->s->accounts->address),
            'erasure.resource_reconciliation_required',
        );
        self::assertSame(0, count($this->log->accounts($this->s->accounts->clock->now())));
        self::assertSame(0, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM account_cleanup'));
        self::assertSame(1, (int) $this->s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame($this->s->owner->id, $this->core->resources()->accounts->current($this->s->owner)->id);
    }

    protected function setUp(): void
    {
        if ('1' !== getenv('CALENDIFY_TEST_SQL')) {
            self::markTestSkipped(
                'Set CALENDIFY_TEST_SQL=1 with the isolated disposable SQL service described in docs/contributing.md.',
            );
        }
        $this->s = new PublicationScenario();
        $this->core = new CoreFactory($this->s->connection, $this->s->accounts->clock);
        $this->directory = sys_get_temp_dir() . '/calendify-automatic-confirmation-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
        $this->erasure = (new SecurityFactory(
            $this->s->connection,
            $this->s->accounts->clock,
            $this->s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))
            ->accountErasure($this->s->accounts->hasher, $this->log);
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            $this->s->connection->close();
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

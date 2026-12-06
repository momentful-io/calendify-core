<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\ErasureLog;
use Calendify\Core\Orchestration\AccountErasure;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices as SecurityFactory;
use Calendify\Core\Tests\Fixtures\Accounts\TestAccounts;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices as CoreFactory;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

/** Fixed approved run footprints, independent of start creation and source records. */
final class ErasureRunDeletionTest extends TestCase
{
    private PublicationScenario $base;
    private CoreFactory $core;
    private AuthenticatedAccount $subject;
    private ErasureLog $log;
    private string $directory;
    private Identity $calendar;

    public function testCurrentSoleOwnerCanDeleteStartWithAnotherHistoricalCreatorWithoutDeletingProgramme(): void
    {
        $s = $this->base;
        $id = $this->footprint($this->subject, [[$this->subject, 'active']], $s->owner);
        $independent = $this->footprint($s->owner, [[$s->owner, 'active']], $s->owner);
        $internal = $this->internal($id);
        $receipt = $this->confirm();
        self::assertFalse($receipt->cleanupPending);
        self::assertFalse($this->exists($id));
        self::assertTrue($this->exists($independent));
        self::assertSame(1, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame($s->owner->id, $this->core->resources()->accounts->current($s->owner)->id);
        self::assertSame(
            0,
            (int) $s->connection->fetchOne(
                "SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
                [$internal],
            ),
        );
    }

    /** Fixed synthetic footprint only; creator may differ from genuine owner.
     * @param list<array{AuthenticatedAccount,string}> $participants
     */
    private function footprint(
        ?AuthenticatedAccount $owner,
        array $participants,
        ?AuthenticatedAccount $creator,
    ): Identity {
        $s = $this->base;
        $id = Identity::create();
        $s->connection->insert('collection_run', [
            'public_uuid' => $id->bytes(),
            'collection_id' => $s->internal($this->calendar),
            'created_by' => null === $creator ? null : $s->accounts->internal($creator),
            'anchor_date' => '2026-11-01',
            'timezone' => 'UTC',
            'created_at' => '2026-11-01 00:00:00',
        ], ['public_uuid' => ParameterType::BINARY]);
        $run = (string) $s->connection->lastInsertId();
        $s->connection->insert('ownership_scope', ['collection_run_id' => $run, 'resolved' => 1]);
        $scope = (string) $s->connection->lastInsertId();
        if (null !== $owner) {
            $s->connection->insert(
                'ownership_member',
                ['scope_id' => $scope, 'account_id' => $s->accounts->internal($owner)],
            );
        }
        foreach ($participants as [$actor, $state]) {
            $s->connection->insert(
                'collection_subscription',
                [
                    'run_id' => $run,
                    'account_id' => $s->accounts->internal($actor),
                    'state' => $state,
                    'role_key' => 'participant',
                    'notifications' => 0,
                ],
            );
        }
        $s->connection->insert('cache_evaluation_coverage', [
            'unit_kind' => 'run',
            'unit_id' => $run,
            'generation_token' => random_bytes(16),
            'date_from' => '2026-11-01',
            'date_until' => '2026-11-02',
            'utc_from' => '2026-11-01 00:00:00',
            'utc_until' => '2026-11-02 00:00:00',
            'fingerprint' => str_repeat('f', 32),
            'expected_row_count' => 0,
            'completed_at' => '2026-11-01 00:00:00',
        ], ['generation_token' => ParameterType::BINARY, 'fingerprint' => ParameterType::BINARY]);

        return $id;
    }

    private function internal(Identity $id): string
    {
        return (string) $this->base->connection->fetchOne(
            'SELECT id FROM collection_run WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    private function confirm(): AccountErasureResult
    {
        return $this->api()->confirm($this->subject, TestAccounts::PASSWORD, $this->base->accounts->address);
    }

    private function api(): AccountErasure
    {
        $s = $this->base;

        return (new SecurityFactory(
            $s->connection,
            $s->accounts->clock,
            $s->accounts->securityDirectory,
            str_repeat('synthetic-only-key', 3),
        ))->accountErasure($s->accounts->hasher, $this->log);
    }

    private function exists(Identity $id): bool
    {
        return false !== $this->base->connection->fetchOne(
            'SELECT id FROM collection_run WHERE public_uuid=?',
            [$id->bytes()],
            [ParameterType::BINARY],
        );
    }

    public function testUnknownOrphanDependencyRefusesBeforeIntentAndDoesNotSilentlyCascade(): void
    {
        $s = $this->base;
        $id = $this->footprint(null, [[$this->subject, 'ended']], null);
        $internal = $this->internal($id);
        $s->connection->executeStatement(
            'CREATE TABLE invented_run_dependency(id BIGINT UNSIGNED PRIMARY KEY,run_id BIGINT UNSIGNED NOT NULL,note VARCHAR(80) NOT NULL,FOREIGN KEY(run_id) REFERENCES collection_run(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $s->connection->insert(
            'invented_run_dependency',
            ['id' => 1, 'run_id' => $internal, 'note' => 'Independent extension state'],
        );
        $code = null;
        try {
            $this->confirm();
        } catch (DomainException $failure) {
            $code = $failure->getMessage();
        }
        self::assertSame(
            [
                'refusal' => 'erasure.resource_reconciliation_required',
                'run' => true,
                'dependency' => 1,
                'logEntries' => 0,
            ],
            [
                'refusal' => $code,
                'run' => $this->exists($id),
                'dependency' => (int) $s->connection->fetchOne('SELECT COUNT(*) FROM invented_run_dependency'),
                'logEntries' => count($this->log->accounts($this->base->accounts->clock->now())),
            ],
        );
    }

    public function testEndedParticipantPreservesSharedStartAndPrivatePreferences(): void
    {
        $s = $this->base;
        $other = $s->accounts->active('OtherParticipant', 'other-participant@example.invalid');
        $id = $this->footprint($this->subject, [[$this->subject, 'active'], [$other, 'ended']], $this->subject);
        $internal = $this->internal($id);
        $s->connection->executeStatement(
            "UPDATE collection_subscription SET notifications=1,role_key='participant' WHERE run_id=? AND account_id=?",
            [$internal, $s->accounts->internal($other)],
        );
        $before = $s->connection->fetchAssociative(
            'SELECT * FROM collection_subscription WHERE run_id=? AND account_id=?',
            [$internal, $s->accounts->internal($other)],
        );
        $receipt = $this->confirm();
        self::assertFalse($receipt->cleanupPending);
        self::assertTrue($this->exists($id));
        self::assertSame(
            $before,
            $s->connection->fetchAssociative('SELECT * FROM collection_subscription WHERE run_id=?', [$internal]),
        );
        self::assertNull($s->connection->fetchOne('SELECT created_by FROM collection_run WHERE id=?', [$internal]));
    }

    public function testUnknownSelectedRunReferenceBlocksBeforeIntent(): void
    {
        $s = $this->base;
        $id = $this->footprint($this->subject, [], $this->subject);
        $s->connection->executeStatement(
            'CREATE TABLE invented_run_dependency(id BIGINT UNSIGNED PRIMARY KEY,run_id BIGINT UNSIGNED,FOREIGN KEY(run_id) REFERENCES collection_run(id) ON DELETE CASCADE) ENGINE=InnoDB',
        );
        $this->refused(fn() => $this->confirm(), 'erasure.resource_reconciliation_required');
        self::assertTrue($this->exists($id));
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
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

    public function testLateRunDeleteFailureRollsBackPrivateStateAndExplicitRetryCompletes(): void
    {
        $s = $this->base;
        $id = $this->footprint($this->subject, [[$this->subject, 'active']], $this->subject);
        $s->connection->executeStatement(
            "CREATE TRIGGER invented_run_erasure_failure BEFORE DELETE ON collection_run FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='invented run erasure failure'",
        );
        try {
            $this->confirm();
            self::fail('Injected deletion failure must roll back private SQL.');
        } catch (DatabaseException) {
            self::assertTrue($this->exists($id));
            self::assertSame(
                1,
                (int) $s->connection->fetchOne(
                    'SELECT COUNT(*) FROM collection_subscription WHERE run_id=?',
                    [$this->internal($id)],
                ),
            );
            self::assertSame([], $this->log->accounts($s->accounts->clock->now()));
        } finally {
            $s->connection->executeStatement('DROP TRIGGER invented_run_erasure_failure');
        }
        $result = $this->confirm();
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse($this->exists($id));
    }

    public function testSelectedOwnedProgrammeAndRunDeleteInReferenceOrder(): void
    {
        $s = $this->base;
        $this->subject = $s->owner;
        $id = $this->footprint($this->subject, [[$this->subject, 'active']], $this->subject);
        $receipt = $this->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address);
        self::assertFalse($receipt->cleanupPending);
        self::assertFalse($this->exists($id));
        self::assertSame(0, (int) $s->connection->fetchOne("SELECT COUNT(*) FROM account WHERE kind='managed'"));
        self::assertSame(0, (int) $s->connection->fetchOne('SELECT COUNT(*) FROM publication'));
        self::assertSame(
            0,
            (int) $s->connection->fetchOne("SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run'"),
        );
    }

    public function testForeignRunPrivateCountersDoNotChangeTheGenericRefusalOrDeleteItsAssociation(): void
    {
        $s = $this->base;
        $id = $this->footprint($this->subject, [[$this->subject, 'active']], $this->subject);
        $internal = $this->internal($id);
        $this->refused(fn() => $this
            ->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        $s->connection->executeStatement('UPDATE collection_run SET version=version+1 WHERE id=?', [$internal]);
        $s->connection->executeStatement(
            'UPDATE ownership_scope SET version=version+1 WHERE collection_run_id=?',
            [$internal],
        );
        $this->refused(fn() => $this
            ->api()->confirm($s->owner, TestAccounts::PASSWORD, $s->accounts->address),
            'erasure.resource_reconciliation_required');
        self::assertTrue($this->exists($id));
        self::assertSame(
            1,
            (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription WHERE run_id=?', [$internal]),
        );
        self::assertSame(0, count($this->log->accounts($this->base->accounts->clock->now())));
    }

    public function testExplicitLoggedAccountErasureRemovesRestoredOwnedStartAndPrivateAssociation(): void
    {
        $s = $this->base;
        $id = $this->footprint($this->subject, [[$this->subject, 'active']], $this->subject);
        $internal = $this->internal($id);
        $account = $s->accounts->internal($this->subject);
        $scope = (string) $s->connection->fetchOne(
            'SELECT id FROM ownership_scope WHERE collection_run_id=?',
            [$internal],
        );
        $filters = [
            'account' => ['id', $account],
            'collection_run' => ['id', $internal],
            'role_assignment' => ['account_id', $account],
            'ownership_scope' => ['id', $scope],
            'ownership_member' => ['scope_id', $scope],
            'ownership_grant' => ['scope_id', $scope],
            'collection_subscription' => ['run_id', $internal],
        ];
        $snapshot = [];
        foreach ($filters as $table => [$column, $value]) {
            $snapshot[$table] = $s->connection->fetchAllAssociative(
                'SELECT * FROM ' . $table . ' WHERE ' . $column . '=?',
                [$value],
            );
        }
        $snapshot['cache_evaluation_coverage'] = $s->connection->fetchAllAssociative(
            "SELECT * FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
            [$internal],
        );
        $receipt = $this->confirm();
        self::assertFalse($receipt->cleanupPending);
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
        $result = $this->api()->eraseRestored($s->admin, $this->subject->id);
        self::assertTrue($result->logRecorded);
        self::assertFalse($result->cleanupPending);
        self::assertFalse($this->exists($id));
        self::assertSame(
            0,
            (int) $s->connection->fetchOne('SELECT COUNT(*) FROM collection_subscription WHERE run_id=?', [$internal]),
        );
        self::assertSame(
            0,
            (int) $s->connection->fetchOne(
                "SELECT COUNT(*) FROM cache_evaluation_coverage WHERE unit_kind='run' AND unit_id=?",
                [$internal],
            ),
        );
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
        $this->subject = $s->accounts->active('RunOwner', 'run-owner@example.invalid');
        $this->calendar = $s->calendar()->id;
        $this->directory = sys_get_temp_dir() . '/calendify-erasure-run-' . bin2hex(random_bytes(12));
        $this->log = new ErasureLog($this->directory);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            $this->base->connection->close();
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

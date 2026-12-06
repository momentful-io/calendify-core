<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Accounts;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\IdentityAccess\Dto\AccountLoginMethods;
use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\Operations\Importing\Imports;
use Calendify\Core\Api\Publishing\Dto\EntryPatch;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Accounts\Social\ProviderProofWorkflow;
use Calendify\Core\Shared\Security\AuthorizationDenied;
use Calendify\Core\Tests\Fixtures\Accounts\SecurityServices;
use Calendify\Core\Tests\Fixtures\Importing\ImportServices;
use Calendify\Core\Tests\Fixtures\Importing\InventedImportDocument;
use Calendify\Core\Tests\Fixtures\Publishing\PublicationScenario;
use Calendify\Core\Tests\Fixtures\Shared\CoreServices;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use Calendify\Core\Tests\Fixtures\Shared\InstallationQueryGate;
use Calendify\Core\Tests\Fixtures\Shared\QueryRecording;
use Calendify\Core\Tests\Fixtures\Shared\SyntheticDatabase;
use Closure;
use Doctrine\DBAL\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

/** Real independent connections overlap at explicit SQL boundaries; no timing-only concurrency assertion. */
final class StatusReadConcurrencyTest extends TestCase
{
    private PublicationScenario $s;
    private Identity $source;
    private Identity $run;
    private Identity $entry;

    /** @return iterable<string,array{string}> */
    public static function reads(): iterable
    {
        foreach (['login-methods', 'import-source', 'import-run', 'moderation-status'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('reads')]
    public function testConflictingUncommittedWritesDoNotHideCommittedStatus(string $name): void
    {
        $expected = $this->read($name, $this->s->connection);
        $queries = new QueryRecording();
        $reader = SyntheticDatabase::connect(queryGate: $queries);
        $reader->executeStatement('SET SESSION innodb_lock_wait_timeout=1');
        $writer = $this->s->connection;
        $writer->beginTransaction();
        try {
            $writer->executeStatement(
                'UPDATE account SET version=version+1 WHERE id IN (?,?)',
                [$this->s->accounts->internal($this->s->owner), $this->publisher()],
            );
            $writer->executeStatement(
                'UPDATE import_source SET version=version+1 WHERE public_uuid=?',
                [$this->source->bytes()],
            );
            $writer->executeStatement('UPDATE import_run SET state=state WHERE public_uuid=?', [$this->run->bytes()]);
            $writer->executeStatement(
                'UPDATE publication SET version=version+1 WHERE id=?',
                [$this->s->internal($this->entry)],
            );
            $queries->statements = [];
            self::assertEquals($expected, $this->read($name, $reader));
            $this->ordinary($reader, $queries);
            $writer->commit();
            $after = $this->read($name, $reader);
            if ('import-run' === $name) {
                self::assertEquals($expected, $after, 'Recorded checkpoint is independent of another source write.');
            } else {
                self::assertNotEquals($expected, $after);
            }
        } finally {
            $reader->close();
        }
    }

    private function read(string $name, Connection $connection): object
    {
        return match ($name) {
            'login-methods' => (new SecurityServices(
                $connection,
                $this->s->accounts->clock,
                sys_get_temp_dir() . '/status-read-security',
                str_repeat('synthetic-status-key-', 3),
            ))
                ->providerProofs([])->loginMethods($this->s->owner),
            'import-source' => $this->imports($connection)->sources->current($this->s->owner, $this->source),
            'import-run' => $this->imports($connection)->runs->current($this->s->owner, $this->source, $this->run),
            'moderation-status' => (new CoreServices($connection, $this->s->accounts->clock))
                ->moderationInspection()->status($this->s->owner, $this->entry),
            default => throw new LogicException('test.unknown_status'),
        };
    }

    private function publisher(): string
    {
        return (string) $this->s->connection->fetchOne(
            'SELECT id FROM account WHERE public_uuid=?',
            [$this->s->publisher->bytes()],
        );
    }

    private function ordinary(Connection $connection, QueryRecording $queries): void
    {
        self::assertFalse($connection->isTransactionActive());
        foreach ($queries->statements as $query) {
            self::assertDoesNotMatchRegularExpression(
                '/FOR UPDATE|LOCK IN SHARE MODE|START TRANSACTION|^BEGIN\b/i',
                $query,
            );
        }
    }

    #[DataProvider('reads')]
    public function testSameActorReadersOverlapWithoutTransactionsOrSerialization(string $name): void
    {
        $second = SyntheticDatabase::connect();
        $first = null;
        $overlapped = false;
        $gate = new InstallationQueryGate(function () use ($name, $second, &$first, &$overlapped): void {
            self::assertInstanceOf(Connection::class, $first);
            self::assertFalse($first->isTransactionActive());
            $this->read($name, $second);
            self::assertFalse($second->isTransactionActive());
            $overlapped = true;
        });
        $first = SyntheticDatabase::connect(queryGate: $gate);
        try {
            $this->read($name, $first);
            self::assertTrue($overlapped);
        } finally {
            $first->close();
            $second->close();
        }
    }

    #[DataProvider('reads')]
    public function testPriorSecurityRevocationIsEnforced(string $name): void
    {
        $this->s->connection->executeStatement(
            'UPDATE account SET security_version=security_version+1 WHERE id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        $this->expectException(AuthenticationFailed::class);
        $this->read($name, $this->s->connection);
    }

    public function testImportStatusReportsCommittedCursorDuringRealGraphAdvance(): void
    {
        $reader = SyntheticDatabase::connect();
        $overlapped = false;
        $writer = SyntheticDatabase::connect(
            queryGate: new InstallationQueryGate(
                function () use ($reader, &$overlapped): void {
                    $status = $this->imports($reader)->runs->current($this->s->owner, $this->source, $this->run);
                    self::assertSame(0, $status->nextGraph);
                    self::assertSame('1', $status->sourceVersion);
                    self::assertSame(
                        '1',
                        $this->imports($reader)->sources->current($this->s->owner, $this->source)->version,
                    );
                    self::assertFalse($reader->isTransactionActive());
                    $overlapped = true;
                }, 'UPDATE import_run SET checkpoint',
            ),
        );
        try {
            $written = $this->imports($writer)->runs->advance(
                $this->s->owner,
                $this->source,
                $this->run,
                0,
                InventedImportDocument::create($this->s->publisher),
            );
            self::assertTrue($overlapped);
            self::assertSame(1, $written->nextGraph);
            self::assertEquals(
                $written,
                $this->imports($reader)->runs->current($this->s->owner, $this->source, $this->run),
            );
        } finally {
            $writer->close();
            $reader->close();
        }
    }

    public function testPriorGrantRevocationRejectsImportAndModerationStatus(): void
    {
        $this->s->connection->executeStatement(
            'DELETE FROM role_assignment WHERE account_id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        foreach (['import-source', 'import-run', 'moderation-status'] as $name) {
            try {
                $this->read($name, $this->s->connection);
                self::fail('Revoked grant must not admit ' . $name);
            } catch (AuthorizationDenied $failure) {
                self::assertSame('access.denied', $failure->getMessage());
            }
        }
    }

    public function testStaleReadRevisionsStillFailTheActualWrites(): void
    {
        $core = new CoreServices($this->s->connection, $this->s->accounts->clock);
        $status = $core->moderationInspection()->status($this->s->owner, $this->entry);
        $core->resources()->entries->update(
            $this->s->owner,
            $this->entry,
            $status->version,
            EntryPatch::in('en')->withTitle('Changed'),
        );
        $this->precondition(
            fn() => $core->resources()->entries->update(
                $this->s->owner,
                $this->entry,
                $status->version,
                EntryPatch::in('en')->withTitle('Stale'),
            ),
        );
        $imports = $this->imports($this->s->connection);
        $revision = $imports->sources->current($this->s->owner, $this->source);
        $imports->runs->advance(
            $this->s->owner,
            $this->source,
            $this->run,
            0,
            InventedImportDocument::create($this->s->publisher),
        );
        $this->precondition(
            fn() => $imports->runs->begin(
                $this->s->owner,
                $this->source,
                Identity::create(),
                $revision->version,
                InventedImportDocument::create($this->s->publisher),
            ),
        );
        $this->s->connection->executeStatement(
            'UPDATE account SET password_hash=NULL WHERE id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        $methods = $this->read('login-methods', $this->s->connection);
        self::assertInstanceOf(AccountLoginMethods::class, $methods);
        $this->s->connection->executeStatement(
            'UPDATE account SET version=version+1 WHERE id=?',
            [$this->s->accounts->internal($this->s->owner)],
        );
        $this->precondition(
            fn() => InjectedServices::make(ProviderProofWorkflow::class, [$this->s->connection])->begin(
                $this->s->owner,
                Identity::create(),
                SensitiveAccountAction::Email,
                $methods->version,
                $this->s->accounts->clock->now(),
                static fn() => throw new LogicException('Stale proof must fail before provider I/O.'),
            ),
        );
    }

    private function precondition(Closure $write): void
    {
        try {
            $write();
            self::fail('Stale revision must fail.');
        } catch (OperationFailed $failure) {
            self::assertSame('write.precondition_failed', $failure->detailCode());
        }
    }

    public function testModerationStatusEmitsItsAuditImmediatelyAndLoggingFailureRemainsNonfatal(): void
    {
        $events = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger
            ->method('log')->willReturnCallback(
                static function (mixed $level, string|Stringable $message, array $context) use (&$events): void {
                    $events[] = ['event' => (string) $message, 'level' => $level] + $context;
                    throw new RuntimeException('Synthetic unavailable log sink');
                },
            );
        $reader = SyntheticDatabase::connect(operationLogger: $logger);
        $failureLog = sys_get_temp_dir() . '/moderation-status-failure-' . bin2hex(random_bytes(8));
        $previous = ini_set('error_log', $failureLog);
        try {
            $status = (new CoreServices($reader, $this->s->accounts->clock))
                ->moderationInspection()->status($this->s->owner, $this->entry);
            self::assertSame('1', $status->version);
            self::assertCount(1, $events);
            self::assertSame('moderation.status', $events[0]['event']);
            self::assertSame('success', $events[0]['result']);
            self::assertSame((string) $this->s->owner->id, $events[0]['actor']);
            self::assertSame((string) $this->entry, $events[0]['resource']);
            self::assertSame('1', $events[0]['resourceVersion']);
            self::assertSame('1', $events[0]['accessVersion']);
            self::assertFalse($reader->isTransactionActive());
            $failure = file_get_contents($failureLog);
            self::assertIsString($failure);
            self::assertStringContainsString('calendify.operation_log_write_failed', $failure);
            self::assertStringNotContainsString('Synthetic unavailable log sink', $failure);
        } finally {
            ini_set('error_log', $previous);
            $reader->close();
            if (is_file($failureLog)) {
                unlink($failureLog);
            }
        }
    }

    protected function setUp(): void
    {
        $this->s = new PublicationScenario();
        $this->entry = $this->s->event()->id;
        $this->source = $this->imports($this->s->connection)->sources->register(
            $this->s->owner,
            $this->s->publisher,
            'status.concurrent',
            'synthetic.notes:1',
        )->id;
        $this->run = Identity::create();
        $this->imports($this->s->connection)->runs->begin(
            $this->s->owner,
            $this->source,
            $this->run,
            '1',
            InventedImportDocument::create($this->s->publisher),
        );
    }

    private function imports(Connection $connection): Imports
    {
        return (new ImportServices())->create($connection, $this->s->accounts->clock, [new EventType()]);
    }

    protected function tearDown(): void
    {
        if ($this->s->connection->isTransactionActive()) {
            $this->s->connection->rollBack();
        }
        $this->s->connection->close();
    }
}

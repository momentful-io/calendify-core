<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Shared;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Builtin\Type\EventType;
use Calendify\Core\Module\Publishing\ModerationInspection;
use Calendify\Core\Orchestration\TransactionManager;
use Calendify\Core\Shared\Extension\TypeRegistry;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Tests\Fixtures\Shared\InjectedServices;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

#[Group('local-integration')]
final class OperationLogTest extends TestCase
{
    private string $directory;

    public function testDenialLoggingDoesNotConnectOrWriteAnyDatabaseTable(): void
    {
        $connection = DriverManager::getConnection(
            [
                'driver' => 'pdo_sqlite',
                'memory' => true,
                'calendify_operation_logger' => new JsonFileLogger($this->directory),
            ],
        );
        InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')
            ->authenticationDenied();
        InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')->denied(
            'publication.read',
            null,
            Identity::create(),
        );
        self::assertFalse($connection->isConnected());
        $files = glob($this->directory . '/security-*.jsonl');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        $lines = file($files[0], \FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $rows = array_map(static fn(string $line): array => json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            $lines);
        self::assertSame(['authentication.rejected', 'authorization.denied'], array_column($rows, 'event'));
    }

    public function testSuccessEventsAppearOnlyAfterCommitAndRollbackDiscardsThem(): void
    {
        $connection = DriverManager::getConnection(
            [
                'driver' => 'pdo_sqlite',
                'memory' => true,
                'calendify_operation_logger' => new JsonFileLogger($this->directory),
            ],
        );
        $connection->executeStatement('CREATE TABLE example(value INTEGER)');
        $now = new DateTimeImmutable('2026-11-14T12:00:00Z');
        $transactions = InjectedServices::make(TransactionManager::class, [$connection]);
        try {
            $transactions->run(function () use ($connection, $now): void {
                $connection->insert('example', ['value' => 1]);
                InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')
                    ->record('example.rolled_back', 'success', $now);
                self::assertSame([], glob($this->directory . '/*.jsonl'));
                throw new DomainException('example.rollback');
            });
        } catch (DomainException $failure) {
            self::assertSame('example.rollback', $failure->getMessage());
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM example'));
        self::assertSame([], glob($this->directory . '/*.jsonl'));
        $transactions->run(function () use ($connection, $now): void {
            $connection->insert('example', ['value' => 2]);
            InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')
                ->record('example.committed', 'success', $now);
            self::assertSame([], glob($this->directory . '/*.jsonl'));
        });
        $rows = file($this->directory . '/activity-2026-11-14.jsonl', \FILE_IGNORE_NEW_LINES);
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertSame('example.committed', json_decode($rows[0], true, flags: \JSON_THROW_ON_ERROR)['event']);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM example'));
    }

    public function testFileFailureCannotRollbackOrRetryCommittedDomainWorkAndReportsSafeCode(): void
    {
        $target = $this->directory . '/retained';
        file_put_contents($target, 'unchanged');
        symlink($target, $this->directory . '/activity-2026-11-14.jsonl');
        $connection = DriverManager::getConnection(
            [
                'driver' => 'pdo_sqlite',
                'memory' => true,
                'calendify_operation_logger' => new JsonFileLogger($this->directory),
            ],
        );
        $connection->executeStatement('CREATE TABLE example(value INTEGER)');
        $previous = ini_set('error_log', $this->directory . '/failure');
        try {
            $result = InjectedServices::make(TransactionManager::class, [$connection])->run(
                function () use ($connection): string {
                    $connection->insert('example', ['value' => 1]);
                    InjectedServices::service(
                        $connection,
                        OperationLog::class,
                        'calendify.core.shared.log.operationlog',
                    )->record('example.committed', 'success', new DateTimeImmutable('2026-11-14T12:00:00Z'));

                    return 'committed';
                },
            );
        } finally {
            ini_set('error_log', $previous);
        }
        self::assertSame('committed', $result);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM example'));
        self::assertSame('unchanged', file_get_contents($target));
        $failureLog = file_get_contents($this->directory . '/failure');
        self::assertIsString($failureLog);
        self::assertStringContainsString('calendify.operation_log_write_failed', $failureLog);
    }

    public function testFileBoundaryDropsPrivateContextAndRetainsUuidMetadata(): void
    {
        $actor = Identity::create();
        $logger = new JsonFileLogger($this->directory);
        $logger->info('authentication.login', [
            'actor' => (string) $actor,
            'email' => 'private@example.invalid',
            'password' => 'private secret',
            'reasonCode' => 'private@example.invalid',
            'occurredAt' => '2026-11-14T12:00:00.000000Z',
        ]);
        $line = file_get_contents($this->directory . '/security-2026-11-14.jsonl');
        self::assertIsString($line);
        self::assertStringNotContainsString('private', $line);
        self::assertSame(
            [
                'event' => 'authentication.login',
                'level' => 'info',
                'actor' => (string) $actor,
                'occurredAt' => '2026-11-14T12:00:00.000000Z',
            ],
            json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testRequiredHeldInspectionLogFailureNeverReturnsThePrivateResult(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('log')->willThrowException(new RuntimeException('untrusted private sink detail'));
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true, 'calendify_operation_logger' => $logger],
        );
        $previous = ini_set('error_log', $this->directory . '/failure');
        $returned = false;
        try {
            InjectedServices::make(TransactionManager::class, [$connection])->run(
                function () use ($connection): string {
                    $connection->fetchOne('SELECT 1');
                    InjectedServices::service(
                        $connection,
                        OperationLog::class,
                        'calendify.core.shared.log.operationlog',
                    )->record(
                        'moderation.inspect',
                        'success',
                        new DateTimeImmutable('2026-11-15T12:00:00Z'),
                        reason: 'Required inspection purpose',
                    );

                    return 'Synthetic private held body';
                },
            );
            $returned = true;
        } catch (RuntimeException $failure) {
            self::assertSame('moderation.inspection_log_unavailable', $failure->getMessage());
        } finally {
            ini_set('error_log', $previous);
        }
        self::assertFalse($returned);
        self::assertFalse($connection->isTransactionActive());
        $error = file_get_contents($this->directory . '/failure');
        self::assertIsString($error);
        self::assertStringContainsString('calendify.operation_log_write_failed', $error);
        self::assertStringNotContainsString('private', $error);
    }

    public function testUnrecordableInspectionPurposeIsRejectedBeforeConnectingOrReadingPrivateContent(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $queries = InjectedServices::make(
            ModerationInspection::class,
            [$connection, new MockClock('2026-11-15T12:00:00Z'), new TypeRegistry([new EventType()])],
        );
        try {
            $queries->inspectHeld(
                new AuthenticatedAccount(Identity::create(), '1'),
                Identity::create(),
                "Synthetic purpose\0",
            );
            self::fail('The purpose must satisfy the same text rules as other moderation actions.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('moderation.reason_required', $failure->getMessage());
        }
        self::assertFalse($connection->isConnected());
    }

    public function testIncompletePriorWriteCannotSilentlyConsumeTheNextFileEvent(): void
    {
        $path = $this->directory . '/activity-2026-11-15.jsonl';
        $partial = '{"id":"unfinished';
        file_put_contents($path, $partial);
        $written = false;
        try {
            (new JsonFileLogger($this->directory))->info(
                'example.committed',
                ['id' => (string) Identity::create(), 'occurredAt' => '2026-11-15T12:00:00.000000Z'],
            );
            $written = true;
        } catch (RuntimeException $failure) {
            self::assertSame('log.invalid_record', $failure->getMessage());
        }
        self::assertFalse($written);
        self::assertSame($partial, file_get_contents($path));
    }

    public function testRequiredModerationReasonsSurviveFileWriteAndInspectionWithoutOpeningOtherPayloadFields(): void
    {
        $logger = new JsonFileLogger($this->directory);
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true, 'calendify_operation_logger' => $logger],
        );
        $now = new DateTimeImmutable('2026-11-15T12:00:00Z');
        $reason = 'Synthetic review: ' . str_repeat('🗓', 1982);
        foreach (
            [
                'moderation.hold',
                'moderation.release',
                'moderation.inspect',
                'discovery.enable',
                'discovery.disable',
                'account.status',
            ] as $event
        ) {
            InjectedServices::service($connection, OperationLog::class, 'calendify.core.shared.log.operationlog')
                ->record($event, 'account.status' === $event ? 'blocked' : 'success', $now, reason: $reason);
            $page = $logger->read($now, action: $event);
            self::assertCount(1, $page['items']);
            self::assertSame(0, $page['ignoredLines']);
            self::assertSame($reason, $page['items'][0]['moderationReason'] ?? null);
        }
        $logger->info('authentication.login', [
            'id' => (string) Identity::create(),
            'occurredAt' => '2026-11-15T12:00:00.000000Z',
            'moderationReason' => 'private secret',
            'reason' => 'private@example.invalid',
            'body' => 'private text',
        ]);
        $security = file_get_contents($this->directory . '/security-2026-11-15.jsonl');
        self::assertIsString($security);
        self::assertStringNotContainsString('private', $security);
        self::assertFalse($connection->isConnected());
    }

    public function testInspectionFiltersPagesAndDailyRetentionRunsOnlyExplicitly(): void
    {
        $logger = new JsonFileLogger($this->directory, 30);
        $first = Identity::create();
        $second = Identity::create();
        $logger->info(
            'example.expired',
            ['id' => (string) Identity::create(), 'result' => 'success', 'occurredAt' => '2026-10-01T12:00:00.000000Z'],
        );
        $logger->info(
            'authentication.login',
            ['id' => (string) $first, 'result' => 'success', 'occurredAt' => '2026-11-14T12:00:00.000000Z'],
        );
        $logger->info(
            'authentication.login',
            ['id' => (string) $second, 'result' => 'success', 'occurredAt' => '2026-11-14T12:00:00.000000Z'],
        );
        $now = new DateTimeImmutable('2026-11-14T12:00:00Z');
        $page = $logger->read($now, 1, action: 'authentication.login', channel: 'security');
        self::assertTrue($page['more']);
        self::assertSame([(string) $second], array_column($page['items'], 'id'));
        self::assertSame([(string) $first],
            array_column(
                $logger->read($now, 1, before: (string) $second, action: 'authentication.login')['items'],
                'id',
            ));
        self::assertSame([], $logger->read($now, result: 'failed')['items']);
        self::assertFileExists($this->directory . '/activity-2026-10-01.jsonl');
        self::assertSame(1, $logger->prune($now));
        self::assertFileDoesNotExist($this->directory . '/activity-2026-10-01.jsonl');
        self::assertFileExists($this->directory . '/security-2026-11-14.jsonl');
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/calendify-operation-log-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }
}

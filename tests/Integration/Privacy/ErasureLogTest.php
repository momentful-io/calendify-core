<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Privacy\ErasureLog;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('local-integration')]
final class ErasureLogTest extends TestCase
{
    private string $directory;

    public function testStoresOnlyUuidAndUtcTimeAndInspectionDoesNotPrune(): void
    {
        $log = new ErasureLog($this->directory, 30);
        $account = Identity::create();
        $at = new DateTimeImmutable('2026-11-14T12:00:00+02:00');
        $log->append($account, $at);
        $line = file_get_contents($this->directory . '/erasure.jsonl');
        self::assertIsString($line);
        self::assertSame(['account' => (string) $account, 'erasedAt' => '2026-11-14T10:00:00.000000Z'],
            json_decode($line, true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame([(string) $account => '2026-11-14T10:00:00.000000Z'], $log->accounts($at));
        self::assertSame([], $log->accounts($at->modify('+31 days')));
        self::assertSame($line, file_get_contents($this->directory . '/erasure.jsonl'));
        self::assertSame(0600, fileperms($this->directory . '/erasure.jsonl') & 0777);
        self::assertSame(0, $log->prune($at->modify('+31 days')));
        self::assertSame('', file_get_contents($this->directory . '/erasure.jsonl'));
    }

    public function testPruneKeepsRetainedEntriesAndFurtherAppendUsesCurrentFile(): void
    {
        $log = new ErasureLog($this->directory, 30);
        $at = new DateTimeImmutable('2026-11-14T12:00:00Z');
        $old = Identity::create();
        $current = Identity::create();
        $next = Identity::create();
        $log->append($old, $at->modify('-31 days'));
        $log->append($current, $at);
        self::assertSame(1, $log->prune($at));
        $log->append($next, $at);
        self::assertSame([(string) $current, (string) $next], array_keys($log->accounts($at)));
    }

    public function testZeroRetentionDoesNotPersistErasure(): void
    {
        $log = new ErasureLog($this->directory, 0);
        $at = new DateTimeImmutable('2026-11-14T12:00:00Z');
        self::assertFalse($log->append(Identity::create(), $at));
        self::assertFileDoesNotExist($this->directory . '/erasure.jsonl');
        self::assertSame([], $log->accounts($at));
    }

    public function testInvalidLogCannotSilentlyHideAnErasedAccount(): void
    {
        file_put_contents($this->directory . '/erasure.jsonl', "invalid\n");
        $this->expectExceptionMessage('erasure_log.invalid_record');
        (new ErasureLog($this->directory))->accounts(new DateTimeImmutable('2026-11-14T12:00:00Z'));
    }

    public function testWriteFailureHasSafeCodeAndDoesNotTouchSymlinkTarget(): void
    {
        $target = $this->directory . '/retained';
        file_put_contents($target, 'unchanged');
        symlink($target, $this->directory . '/erasure.jsonl');
        try {
            (new ErasureLog($this->directory))->append(
                Identity::create(),
                new DateTimeImmutable('2026-11-14T12:00:00Z'),
            );
            self::fail('Expected refused symlink');
        } catch (RuntimeException $failure) {
            self::assertSame('erasure_log.file_unavailable', $failure->getMessage());
        }
        self::assertSame('unchanged', file_get_contents($target));
    }

    public function testIncompletePriorWriteRefusesAppendAndPreservesEvidence(): void
    {
        $partial = '{"account":"unfinished';
        file_put_contents($this->directory . '/erasure.jsonl', $partial);
        try {
            (new ErasureLog($this->directory))->append(
                Identity::create(),
                new DateTimeImmutable('2026-11-15T12:00:00Z'),
            );
            self::fail('A new erasure must not report a successful append to a broken record.');
        } catch (RuntimeException $failure) {
            self::assertSame('erasure_log.invalid_record', $failure->getMessage());
        }
        self::assertSame($partial, file_get_contents($this->directory . '/erasure.jsonl'));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/calendify-erasure-log-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }
}

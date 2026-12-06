<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Privacy;

use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplFileInfo;

#[Group('local-integration')]
final class OriginalPrivacyStorageTest extends TestCase
{
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OLD = 'invented original with private metadata';
    private const string CLEAN = 'invented privacy-normalized original';
    private string $directory;
    private LocalOriginalStorage $store;

    /** @return iterable<string,array{bool}> */
    public static function stagingAliases(): iterable
    {
        yield 'symlink' => [false];
        yield 'hardlink' => [true];
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function invalidReservations(): iterable
    {
        yield 'bad old digest' => ['short', hash('sha256', self::CLEAN, true), self::CLEAN];
        yield 'bad new digest' => [hash('sha256', self::OLD, true), 'short', self::CLEAN];
        yield 'wrong bytes' => [hash('sha256', self::OLD, true), hash('sha256', self::CLEAN, true), 'unrelated bytes'];
        yield 'empty bytes' => [hash('sha256', self::OLD, true), hash('sha256', '', true), ''];
    }

    public function testCompleteAtomicReplacementIsPrivateAndSameReservationIsIdempotent(): void
    {
        $this->replace();
        $this->replace();
        self::assertSame(self::CLEAN, $this->store->read(self::KEY, 100));
        clearstatcache(true, $this->directory . '/' . self::KEY);
        self::assertSame(0600, fileperms($this->directory . '/' . self::KEY) & 0777);
        self::assertFileDoesNotExist($this->staging());
        $this->expectExceptionMessage('media.storage_collision');
        $this->store->put(self::KEY, self::OLD);
    }

    private function replace(): void
    {
        $this->store->replaceReserved(
            self::KEY,
            hash('sha256', self::OLD, true),
            hash('sha256', self::CLEAN, true),
            self::CLEAN,
        );
    }

    private function staging(): string
    {
        return $this->directory . '/.privacy-' . self::KEY;
    }

    public function testUnrelatedCurrentBytesCannotBeReplacedByAStaleReservation(): void
    {
        $this->replace();
        try {
            $this->store->replaceReserved(
                self::KEY,
                hash('sha256', self::OLD, true),
                hash('sha256', 'different result', true),
                'different result',
            );
            self::fail('A stale reservation replaced unrelated current bytes.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.original_integrity_failed', $failure->getMessage());
        }
        self::assertSame(self::CLEAN, $this->store->read(self::KEY, 100));
        self::assertFileDoesNotExist($this->staging());
    }

    public function testPrivateInterruptedStagingIsDiscardedBeforeRetryAndOnlyWholeResultIsPublished(): void
    {
        file_put_contents($this->staging(), 'invented interrupted partial result');
        chmod($this->staging(), 0600);
        self::assertSame(self::OLD, $this->store->read(self::KEY, 100));
        $this->replace();
        self::assertSame(self::CLEAN, $this->store->read(self::KEY, 100));
        self::assertFileDoesNotExist($this->staging());
    }

    #[DataProvider('stagingAliases')]
    public function testUnsafeStagingAliasCannotTouchItsTargetOrReplaceTheOriginal(bool $hardlink): void
    {
        $other = $this->directory . '/unrelated';
        file_put_contents($other, 'invented unrelated bytes');
        chmod($other, 0600);
        $hardlink ? link($other, $this->staging()) : symlink($other, $this->staging());
        try {
            $this->replace();
            self::fail('Privacy replacement followed an alias.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.privacy_storage_unavailable', $failure->getMessage());
        }
        self::assertSame('invented unrelated bytes', file_get_contents($other));
        self::assertSame(self::OLD, $this->store->read(self::KEY, 100));
    }

    public function testMissingOriginalCannotBeCreatedByAReplacementReservation(): void
    {
        $this->store->remove(self::KEY);
        $this->expectExceptionMessage('media.original_unavailable');
        $this->replace();
    }

    #[DataProvider('invalidReservations')]
    public function testInvalidReservationIsRejectedBeforeChangingAnyFile(
        string $oldDigest,
        string $newDigest,
        string $bytes,
    ): void {
        try {
            $this->store->replaceReserved(self::KEY, $oldDigest, $newDigest, $bytes);
            self::fail('An invalid reservation changed an original.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('media.invalid_privacy_reservation', $failure->getMessage());
        }
        self::assertSame(self::OLD, $this->store->read(self::KEY, 100));
        self::assertFileDoesNotExist($this->staging());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/calendify-privacy-storage-' . bin2hex(random_bytes(12));
        $this->store = new LocalOriginalStorage($this->directory);
        $this->store->put(self::KEY, self::OLD);
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->directory) as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }
}

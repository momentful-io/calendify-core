<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Integration\Media;

use Calendify\Core\Module\Media\Storage\LocalOriginalStorage;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

#[Group('local-integration')]
final class LocalOriginalStorageTest extends TestCase
{
    private string $base;

    public function testImmutablePrivateWriteBoundedReadAndExactRemoval(): void
    {
        $store = new LocalOriginalStorage($this->base . '/originals');
        $key = str_repeat('a', 64);
        $store->put($key, 'invented original bytes');
        self::assertSame(0600, fileperms($this->base . '/originals/' . $key) & 0777);
        try {
            $store->put($key, 'Do not replace');
            self::fail('Original was overwritten.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.storage_collision', $failure->getMessage());
        }
        $store->put($key, 'invented original bytes');
        self::assertSame('invented original bytes', $store->read($key, 100));
        try {
            $store->read($key, 2);
            self::fail('Oversized object became a truncated success.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.original_unavailable', $failure->getMessage());
        }
        $store->remove($key);
        self::assertFileDoesNotExist($this->base . '/originals/' . $key);
    }

    public function testAliasesAndExcludedDeploymentRootsAreRejectedBeforeCreatingState(): void
    {
        mkdir($this->base . '/site', 0700);
        symlink($this->base . '/site', $this->base . '/alias');
        try {
            new LocalOriginalStorage($this->base . '/alias/originals');
            self::fail('Storage followed an alias.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('media.storage_alias_forbidden', $failure->getMessage());
        }
        try {
            new LocalOriginalStorage($this->base . '/site/originals', [$this->base . '/site']);
            self::fail('Storage was placed inside the deployment.');
        } catch (InvalidArgumentException $failure) {
            self::assertSame('media.storage_not_separate', $failure->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->base . '/site/originals');
    }

    public function testSymlinkObjectsCannotReadOrRemoveAnotherFile(): void
    {
        $store = new LocalOriginalStorage($this->base . '/originals');
        file_put_contents($this->base . '/outside', 'invented unrelated object');
        $key = str_repeat('b', 64);
        symlink($this->base . '/outside', $this->base . '/originals/' . $key);
        try {
            $store->read($key, 100);
            self::fail('Storage read a symbolic-link target.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.original_unavailable', $failure->getMessage());
        }
        try {
            $store->remove($key);
            self::fail('Storage removed a symbolic-link target.');
        } catch (RuntimeException $failure) {
            self::assertSame('media.original_delete_failed', $failure->getMessage());
        }
        self::assertSame('invented unrelated object', file_get_contents($this->base . '/outside'));
    }

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/calendify-media-test-' . bin2hex(random_bytes(12));
        mkdir($this->base, 0700);
    }

    protected function tearDown(): void
    {
        foreach (
            new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $path
        ) {
            $path->isLink() || !$path->isDir() ? unlink($path->getPathname()) : rmdir($path->getPathname());
        }
        rmdir($this->base);
    }
}

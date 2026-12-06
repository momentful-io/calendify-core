<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Storage;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Integration\Contract\Media\OriginalPrivacyStorage;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Protected immutable originals; callers never supply a filename, URL or executable suffix.
 * @internal
 */
final readonly class LocalOriginalStorage implements OriginalPrivacyStorage
{
    private string $directory;

    /** @param list<string> $excludedDirectories Trusted deployment/cache/log/security/session roots. */
    public function __construct(#[SensitiveParameter] string $directory, array $excludedDirectories = [])
    {
        $directory = $this->canonical($directory);
        $this->separate($directory, $excludedDirectories);
        $this->prepare($directory);
        $this->directory = $directory;
    }

    private function canonical(string $path): string
    {
        $path = $this->absolute($path);
        $ancestor = $path;
        $parts = [];
        while (!file_exists($ancestor) && !is_link($ancestor)) {
            array_unshift($parts, basename($ancestor));
            $ancestor = \dirname($ancestor);
        }
        $resolved = realpath($ancestor);
        if (false === $resolved) {
            throw new EnvironmentFailure('media.storage_unavailable');
        }
        $canonical = [] === $parts ? $resolved : rtrim($resolved, '/') . '/' . implode('/', $parts);
        if ($canonical !== $path) {
            throw new InvalidInput('media.storage_alias_forbidden');
        }

        return $canonical;
    }

    private function absolute(string $path): string
    {
        $path = rtrim($path, '/');
        if (!str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '//')
            || preg_match(
                '~(?:^|/)\.\.?(?:/|$)~',
                $path,
            )) {
            throw new InvalidInput('media.invalid_storage_configuration');
        }

        return $path;
    }

    /** @param list<string> $excludedDirectories */
    private function separate(string $directory, array $excludedDirectories): void
    {
        foreach ([\dirname(__DIR__, 4), ...$excludedDirectories] as $excluded) {
            $excluded = $this->canonical($excluded);
            if ($directory === $excluded || str_starts_with($directory, $excluded . '/')
                || str_starts_with(
                    $excluded,
                    $directory . '/',
                )) {
                throw new InvalidInput('media.storage_not_separate');
            }
        }
    }

    private function prepare(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new EnvironmentFailure('media.storage_unavailable');
        }
        $mode = fileperms($directory);
        if (is_link($directory) || false === $mode || 0 !== ($mode & 0077) || !is_writable($directory)) {
            throw new EnvironmentFailure('media.storage_not_private');
        }
    }

    public function put(string $key, #[SensitiveParameter] string $bytes): void
    {
        if ('' === $bytes || \strlen($bytes) > 52428800) {
            throw new InvalidInput('media.invalid_image_size');
        }
        $path = $this->path($key);
        $stream = @fopen($path, 'x+b');
        if (false === $stream) {
            if ($this->matches($key, $bytes)) {
                return;
            }
            throw new EnvironmentFailure('media.storage_collision');
        }
        try {
            if (!chmod($path, 0600)) {
                throw new EnvironmentFailure('media.storage_unavailable');
            }
            $this->write($stream, $bytes);
            if (!fflush($stream)) {
                throw new EnvironmentFailure('media.storage_unavailable');
            }
        } catch (Throwable $failure) {
            @unlink($path);
            throw $failure;
        } finally {
            fclose($stream);
        }
    }

    private function path(string $key): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new InvalidInput('media.invalid_storage_key');
        }

        return $this->directory . '/' . $key;
    }

    private function matches(string $key, #[SensitiveParameter] string $bytes): bool
    {
        try {
            $existing = $this->read($key, \strlen($bytes));
        } catch (RuntimeException) {
            return false;
        }

        return hash_equals(hash('sha256', $existing, true), hash('sha256', $bytes, true));
    }

    public function read(string $key, int $maximumBytes): string
    {
        if ($maximumBytes < 1 || $maximumBytes > 52428800) {
            throw new InvalidInput('media.invalid_read_limit');
        }
        $path = $this->objectPath($key);
        $stream = @fopen($path, 'rb');
        if (false === $stream) {
            throw new EnvironmentFailure('media.original_unavailable');
        }
        try {
            $bytes = stream_get_contents($stream, $maximumBytes + 1);
            if (false === $bytes || '' === $bytes || \strlen($bytes) > $maximumBytes) {
                throw new EnvironmentFailure('media.original_unavailable');
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    private function objectPath(string $key): string
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $mode = @fileperms($path);
        if (is_link($path) || !is_file($path) || false === $mode || 0 !== ($mode & 0077)) {
            throw new EnvironmentFailure('media.original_unavailable');
        }

        return $path;
    }

    /** @param resource $stream */
    private function write($stream, #[SensitiveParameter] string $bytes): void
    {
        $offset = 0;
        while ($offset < \strlen($bytes)) {
            $written = fwrite($stream, substr($bytes, $offset));
            if (false === $written || 0 === $written) {
                throw new EnvironmentFailure('media.storage_unavailable');
            }
            $offset += $written;
        }
    }

    public function remove(string $key): void
    {
        $path = $this->path($key);
        if (is_link($path) || (file_exists($path) && (!is_file($path) || !@unlink($path)))) {
            throw new EnvironmentFailure('media.original_delete_failed');
        }
    }

    public function replaceReserved(
        string $key,
        string $expectedSha256,
        string $replacementSha256,
        #[SensitiveParameter] string $bytes,
    ): void {
        if (32 !== \strlen($expectedSha256) || 32 !== \strlen($replacementSha256) || '' === $bytes
            || \strlen($bytes) > 52428800
            || !hash_equals($replacementSha256, hash('sha256', $bytes, true))) {
            throw new InvalidInput('media.invalid_privacy_reservation');
        }
        $path = $this->objectPath($key);
        $current = hash('sha256', $this->read($key, 52428800), true);
        $replacement = new AtomicOriginalReplacement();
        if (hash_equals($replacementSha256, $current)) {
            $replacement->sync($path);

            return;
        }
        if (!hash_equals($expectedSha256, $current)) {
            throw new EnvironmentFailure('media.original_integrity_failed');
        }
        $replacement->replace($path, $bytes);
    }
}

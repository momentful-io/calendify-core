<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Storage;

use Calendify\Core\Api\Exception\EnvironmentFailure;
use SensitiveParameter;

/** Same-directory private staging and atomic publication under Core's exclusive object reservation.
 * The known original stays intact until the complete replacement is flushed and synced.
 *
 * @internal
 */
final readonly class AtomicOriginalReplacement
{
    public function replace(string $path, #[SensitiveParameter] string $bytes): void
    {
        $temporary = \dirname($path) . '/.privacy-' . basename($path);
        $this->discardStaging($temporary);
        $stream = @fopen($temporary, 'x+b');
        if (false === $stream) {
            throw new EnvironmentFailure('media.privacy_storage_unavailable');
        }
        try {
            if (!chmod($temporary, 0600)) {
                throw new EnvironmentFailure('media.privacy_storage_unavailable');
            }
            $this->write($stream, $bytes);
            if (!fflush($stream) || !fsync($stream)) {
                throw new EnvironmentFailure('media.privacy_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
        if (!@rename($temporary, $path)) {
            throw new EnvironmentFailure('media.privacy_storage_unavailable');
        }
        $this->sync($path);
    }

    private function discardStaging(string $path): void
    {
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        $stat = @lstat($path);
        if (false === $stat || !is_file($path) || is_link($path) || 1 !== $stat['nlink'] || 0 !== ($stat['mode'] & 0077)
            || !@unlink($path)) {
            throw new EnvironmentFailure('media.privacy_storage_unavailable');
        }
    }

    /** @param resource $stream */
    private function write($stream, #[SensitiveParameter] string $bytes): void
    {
        $offset = 0;
        while ($offset < \strlen($bytes)) {
            $written = fwrite($stream, substr($bytes, $offset));
            if (false === $written || 0 === $written) {
                throw new EnvironmentFailure('media.privacy_storage_unavailable');
            }
            $offset += $written;
        }
    }

    /** A successful retry must also finish durability after a previous rename/sync interruption. */
    public function sync(string $path): void
    {
        foreach ([$path, \dirname($path)] as $target) {
            $stream = @fopen($target, 'rb');
            if (false === $stream) {
                throw new EnvironmentFailure('media.privacy_storage_unavailable');
            }
            try {
                if (!fsync($stream)) {
                    throw new EnvironmentFailure('media.privacy_storage_unavailable');
                }
            } finally {
                fclose($stream);
            }
        }
    }
}

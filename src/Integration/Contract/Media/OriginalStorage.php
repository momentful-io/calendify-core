<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\Media;

use SensitiveParameter;

/** Private immutable objects; identical key/content puts are idempotent, different content conflicts.
 * Core performs authority checks before calling this port.
 */
interface OriginalStorage
{
    public function put(string $key, #[SensitiveParameter] string $bytes): void;

    public function read(string $key, int $maximumBytes): string;

    public function remove(string $key): void;
}

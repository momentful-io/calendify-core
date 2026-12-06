<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\Media;

use SensitiveParameter;

/** Optional privileged erasure capability for retained originals.
 * Core reserves expected/replacement digests in SQL before the postcommit replacement.
 * Storage accepts the expected old bytes or the exact reserved replacement, publishes
 * atomically and refuses unrelated bytes, missing originals or unsafe objects.
 */
interface OriginalPrivacyStorage extends OriginalStorage
{
    public function replaceReserved(
        string $key,
        string $expectedSha256,
        string $replacementSha256,
        #[SensitiveParameter] string $bytes,
    ): void;
}

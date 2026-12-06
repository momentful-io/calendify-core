<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

/** Trusted host transport-state write; never domain SQL or an incoming request callback.
 * Implementations durably index pending private session files before writing them so account
 * erasure can remove interrupted writes. Core holds current account/family guards throughout.
 */
interface NativeSessionWriter
{
    public function write(): void;
}

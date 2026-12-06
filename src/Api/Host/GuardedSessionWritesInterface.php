<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Integration\Contract\IdentityAccess\NativeSessionWriter;

/** Library/Native-host boundary only; no HTTP endpoint accepts a writer or asserted actor. */
interface GuardedSessionWritesInterface
{
    public function write(AuthenticatedAccount $actor, NativeSessionWriter $writer): void;
}

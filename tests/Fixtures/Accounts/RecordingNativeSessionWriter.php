<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Accounts;

use Calendify\Core\Integration\Contract\IdentityAccess\NativeSessionWriter;
use Closure;

final class RecordingNativeSessionWriter implements NativeSessionWriter
{
    public int $writes = 0;
    public ?Closure $duringWrite = null;

    public function write(): void
    {
        ++$this->writes;
        if (null !== $this->duringWrite) {
            ($this->duringWrite)();
        }
    }
}

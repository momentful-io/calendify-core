<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

/** Host-implemented persistence port for bounded challenge state; Core calls it during challenge lifecycle operations. */
interface CaptchaStore
{
    public function put(string $key, Dto\CaptchaState $state, int $now): void;

    public function peek(string $key): ?Dto\CaptchaState;

    /** Atomically return/remove a live matching proof hash. Foreign contexts never consume it; a wrong answer in its own context does. */
    public function take(string $key, string $purpose, string $requester, int $now): ?string;
}

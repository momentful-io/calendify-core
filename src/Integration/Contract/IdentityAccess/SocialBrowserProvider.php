<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

/** Optional protected-browser transport capability; ordinary library providers need not implement it. */
interface SocialBrowserProvider extends SocialProvider
{
    /** Restore only server-held exchange context. Never accept this context from an HTTP payload. */
    public function pendingAuthorization(): Dto\ProviderAuthorization;
}

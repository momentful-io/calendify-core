<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;

/** Called under the current account lock; a session never gains a machine capability.
 * @internal
 */
final readonly class SessionAuthorities
{
    public function __construct(private Persistence\SecurityQueries $securityQueries) {}

    public function requireLive(string $account, AuthenticatedAccount $actor, bool $write = true): void
    {
        $rows = $this->securityQueries->liveSessionActions($account, $actor, $write);
        if (1 !== \count($rows)) {
            throw new AuthenticationDenied();
        }
    }
}

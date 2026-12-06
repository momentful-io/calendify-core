<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use Calendify\Core\Api\Value\Identity;

/** Host/extension private account state, coordinated by the Core erasure operation.
 * Registration keys/version form part of the confirmed cleanup plan; a missing participant
 * cannot silently complete it. No callback is accepted from an HTTP request.
 */
interface AccountStateCleanup
{
    public function key(): string;

    /** Fail before confirmation if earlier/unmanaged state cannot be safely attributed/removed. */
    public function assertReady(): void;

    /** Core erases the private actor before this call; its shared managed publishing UUID may remain, and false reports pending work.
     * @phpstan-impure
     */
    public function erase(Identity $account, int $limit): bool;
}

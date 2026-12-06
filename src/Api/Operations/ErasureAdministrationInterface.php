<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;

/** Explicit operator tools; never invoked by ordinary requests or serving admission. */
interface ErasureAdministrationInterface
{
    /** @return list<array{account:string,state:string,erasedAt:string}> */
    public function check(AuthenticatedAccount $administrator): array;

    public function deactivate(AuthenticatedAccount $administrator, Identity $account): void;

    public function erase(AuthenticatedAccount $administrator, Identity $account): AccountErasureResult;

    /** Return whether all outstanding cleanup completed in this requested batch. */
    public function cleanup(AuthenticatedAccount $administrator, int $limit = 100): bool;

    /** Return the number of retained log entries after explicit pruning. */
    public function pruneLog(AuthenticatedAccount $administrator): int;
}

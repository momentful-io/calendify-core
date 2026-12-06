<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Value\Identity;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface PersonalMarksInterface
{
    public function has(AuthenticatedAccount $actor, Identity|SelectionTarget $target, string $kind): bool;

    public function set(
        AuthenticatedAccount $actor,
        Identity|SelectionTarget $target,
        string $kind,
        bool $enabled,
    ): void;

    /** Atomically clear this favorite and, when explicitly requested, its broader publication favorite.
     * Other occurrence favorites and ignore/follow state remain independent.
     */
    public function clearFavorite(
        AuthenticatedAccount $actor,
        SelectionTarget $target,
        bool $includePublication = false,
    ): void;

    /** Exact saved state plus separately identified broader publication marks. Neither changes the other.
     * @param list<SelectionTarget> $targets At most 100 current page targets
     *
     * @return array<string,Dto\PersonalMarkState> Canonical target key -> own exact favorite/ignore state
     */
    public function states(AuthenticatedAccount $actor, array $targets): array;
}

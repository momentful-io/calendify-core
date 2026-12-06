<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Paging;

/** Trusted non-search pagination choice; native search always uses live convenience continuation. */
enum PaginationPolicy: string
{
    case LiveKeyset = 'live_keyset';
    case StrictRestart = 'strict_restart';

    /** Whether continuation binds the complete authorized source dependency context. */
    public function capturesSource(): bool
    {
        return self::StrictRestart === $this;
    }
}

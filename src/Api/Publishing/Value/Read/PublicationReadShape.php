<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Read;

/** Supported editorial read shapes; selection, authority and temporal semantics are identical. */
enum PublicationReadShape: string
{
    case Full = 'full';
    case Summary = 'summary';
    /** Full editorial header with body-free occurrence cards. */
    case Page = 'page';
}

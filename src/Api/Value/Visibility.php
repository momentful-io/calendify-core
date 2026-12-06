<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Value;

/** Audience of a publication or an account profile. A publication reaches it only while it is published and not held. */
enum Visibility: string
{
    /** Only accounts with a grant to read private details. */
    case Private = 'private';

    /** Signed-in people. */
    case Registered = 'registered';

    /** Everyone, also anonymous visitors. */
    case Public = 'public';
}

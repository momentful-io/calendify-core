<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Value\Publication;

/** Authored resource family. Installed type and provider identifiers remain open strings. */
enum PublicationKind: string
{
    case Entry = 'content';
    case Collection = 'collection';
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Configuration;

/** Trusted operator policy, never selected by an incoming publication request. */
enum InheritanceScope: string
{
    case SamePublisher = 'same_publisher';
    case AuthorizedBoth = 'authorized_both';
}

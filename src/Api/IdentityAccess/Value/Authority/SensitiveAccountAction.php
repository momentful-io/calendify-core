<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Authority;

/** Closed purposes for current-account proof; no generic permission or signin grant. */
enum SensitiveAccountAction: string
{
    case Username = 'username';
    case Email = 'email';
    case Password = 'password';
    case Erasure = 'erasure';
    case Link = 'link';
    case Unlink = 'unlink';
}

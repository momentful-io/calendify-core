<?php

declare(strict_types=1);

namespace Calendify\Example\Csv;

use Calendify\Core\Api\Value\Identity;
use Closure;

/** The host owns canonical URLs; the supplied ICS/RSS/Atom formatter receives a typed closure. */
final class CanonicalLinks
{
    /** @return Closure(Identity, string): string */
    public static function callback(): Closure
    {
        return static fn(Identity $id, string $kind): string
            => 'https://calendar.example/' . $kind . '/'
            . rawurlencode((string) $id);
    }
}

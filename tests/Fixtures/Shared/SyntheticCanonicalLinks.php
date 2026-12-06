<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Shared;

use Calendify\Core\Api\Value\Identity;
use Closure;

final class SyntheticCanonicalLinks
{
    /** @return Closure(Identity,string):string */
    public static function callback(): Closure
    {
        return static fn(Identity $id, string $kind): string => 'https://synthetic.invalid/' . (\in_array(
            $kind,
            ['agenda', 'programme_run'],
            true,
        ) ? 'account/' : '') . $kind . '/' . $id;
    }
}

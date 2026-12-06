<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Civil;

use Calendify\Core\Shared\Time\LocalTimeResolver;
use Stringable;

/** Immutable validated IANA timezone identifier; no local-time resolution service is exposed. */
final readonly class Timezone implements Stringable
{
    public function __construct(public string $name)
    {
        (new LocalTimeResolver())->timezone($name);
    }

    public function __toString(): string
    {
        return $this->name;
    }
}

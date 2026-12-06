<?php

declare(strict_types=1);

namespace Calendify\Core\Shared\Paging;

/** An authenticated position, never authority to read its context or resources. */
final readonly class OccurrenceContinuation
{
    public function __construct(public string $context, public OccurrenceOrderKey $after) {}
}

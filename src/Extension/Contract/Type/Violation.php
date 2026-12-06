<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

/** One plugin validation result with a stable code and field location, never a private backend diagnostic. */
final readonly class Violation
{
    public function __construct(public string $code, public string $field, public string $translationKey) {}
}

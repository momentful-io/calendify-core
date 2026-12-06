<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Type;

use Calendify\Core\Api\Value\Identity;

/** Core supplies validated identity/context; extensions return violations, never authority. */
final readonly class ValidationContext
{
    public function __construct(
        public Identity $actor,
        public Identity $publisher,
        public bool $hasAuthoredTime = false,
    ) {}
}

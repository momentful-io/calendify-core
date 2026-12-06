<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Preparation;

/** Explicit maintenance effects; the trusted host chooses when to execute them. */
enum MaintenanceAction: string
{
    case Check = 'check';
    case Rebuild = 'rebuild';
    case Repair = 'repair';

    public function shouldWrite(bool $different): bool
    {
        return match ($this) {
            self::Check => false,
            self::Rebuild => true,
            self::Repair => $different,
        };
    }
}

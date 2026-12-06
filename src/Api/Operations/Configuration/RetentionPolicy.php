<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Trusted operator configuration. Zero means no retained window, never an unlimited one. */
final readonly class RetentionPolicy
{
    public function __construct(public int $auditDays = 30, public int $backupDays = 30)
    {
        foreach ([$auditDays, $backupDays] as $days) {
            if ($days < 0 || $days > 3650) {
                throw new InvalidInput(
                    'retention.invalid_configuration',
                    failureKind: FailureKind::Unavailable,
                    failureCode: 'installation.unavailable',
                );
            }
        }
    }
}

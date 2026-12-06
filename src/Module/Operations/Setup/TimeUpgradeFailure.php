<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Setup;

use Throwable;

/** Closed diagnostic vocabulary shared by the operator service and its adapters. */
final class TimeUpgradeFailure
{
    /** Controlled operator diagnostics; never return extension messages or authored values. */
    public static function code(Throwable $failure): string
    {
        $code = $failure->getMessage();

        return \in_array($code, [
            'time.provider_upgrade_unavailable',
            'time.upgrade_target_changed',
            'time.upgrade_in_progress',
            'time.unrelated_maintenance',
            'time.upgrade_not_started',
            'time.upgrade_source_incomplete',
            'time.fixed_reader_unavailable',
            'time.gap',
            'time.fold',
        ], true)
            ? $code : 'time.upgrade_failed';
    }
}

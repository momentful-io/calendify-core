<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Freshness;

/** Installation policy, shared by all adapters; operating scenarios are not more modes. */
enum FreshnessPolicy: string
{
    case ControlledWrites = 'controlled_writes';
    case VerifyOnRead = 'verify_on_read';
}

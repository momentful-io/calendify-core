<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Value\Preparation;

/** Operator-selected lifecycle of shared collection classification, independent of authorization. */
enum ClassificationCacheMode: string
{
    case Disabled = 'disabled';
    case OnWrite = 'on_write';
    case RebuildOnly = 'rebuild_only';
}

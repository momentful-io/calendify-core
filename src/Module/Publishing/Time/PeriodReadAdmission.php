<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Time;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;

/** Admission to derived period metadata, after independent publication authorization. @internal */
interface PeriodReadAdmission
{
    public function sourceChecksRequired(string $collection, ?ReadPolicy $policy = null): bool;

    public function assertAvailable(string $collection): void;
}

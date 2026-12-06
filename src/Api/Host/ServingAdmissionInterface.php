<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host;

/** Before host authentication/session handling; domain operations also keep their own current guards. */
interface ServingAdmissionInterface
{
    /** @phpstan-impure */
    public function check(): void;
}

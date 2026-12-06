<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations;

/** Local installation policy inspection; not application authentication or a serving-health assertion. */
interface SystemConfigurationInterface
{
    /** @return array<string,mixed> Closed policy projection, excluding secrets, paths and runtime/private data. */
    public function inspect(): array;
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Host;

use Calendify\Core\Api\IdentityAccess\Value\Network\ClientAddress;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface RequestLimitsInterface
{
    public function api(ClientAddress $address): void;
}

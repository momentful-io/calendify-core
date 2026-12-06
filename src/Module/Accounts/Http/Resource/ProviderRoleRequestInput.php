<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class ProviderRoleRequestInput
{
    public function __construct(public string $reason) {}
}

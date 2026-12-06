<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class OwnershipDecisionInput
{
    public function __construct(public string $expectedVersion, public string $decision) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class ManagedAccountInput
{
    public function __construct(public string $displayName, public string $visibility = 'private') {}
}

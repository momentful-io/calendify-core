<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class ProviderRoleReviewInput
{
    public function __construct(public bool $approve, public string $expectedRoleVersion = '') {}
}

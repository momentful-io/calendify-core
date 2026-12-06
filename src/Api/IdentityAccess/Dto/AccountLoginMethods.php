<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

/** Current owner's login-method operation result, excluding provider tokens and credential secrets. */
final readonly class AccountLoginMethods
{
    /** @param list<LinkedProviderMethod> $providers */
    public function __construct(public string $version, public bool $hasLocalPassword, public array $providers) {}
}

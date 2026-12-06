<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequest;
use Calendify\Core\Api\IdentityAccess\Dto\ProviderRoleRequestPage;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Submit and review account requests for the built-in provider role (publishing capability), independent of social identity providers. */
interface ProviderRoleRequestsInterface
{
    public function request(
        Value\Authority\AuthenticatedAccount $actor,
        #[SensitiveParameter] string $reason,
    ): ProviderRoleRequest;

    public function mine(
        Value\Authority\AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
    ): ProviderRoleRequestPage;

    public function pending(
        Value\Authority\AuthenticatedAccount $actor,
        ?Identity $after = null,
        int $limit = 25,
    ): ProviderRoleRequestPage;

    public function withdraw(Value\Authority\AuthenticatedAccount $actor, Identity $request): ProviderRoleRequest;

    public function review(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $request,
        bool $approve,
        string $expectedRoleVersion,
    ): ProviderRoleRequest;
}

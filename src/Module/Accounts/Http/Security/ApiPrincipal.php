<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Security;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ApiPrincipal implements UserInterface
{
    public function __construct(public AuthenticatedAccount $actor) {}

    public function getUserIdentifier(): string
    {
        return (string) $this->actor->id;
    }

    public function getRoles(): array
    {
        return ['ROLE_CORE_CLIENT'];
    }

    public function eraseCredentials(): void {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\ClientCredential;
use Calendify\Core\Api\IdentityAccess\Dto\ClientCredentialPage;
use Calendify\Core\Api\IdentityAccess\Dto\IssuedClientCredential;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;

/** Public typed operation contract; implementations retain current Core authorization and transactions. */
interface ClientCredentialsInterface
{
    public function credentials(
        Value\Authority\AuthenticatedAccount $operator,
        ?Identity $account = null,
        ?Identity $after = null,
        int $limit = 25,
    ): ClientCredentialPage;

    public function credential(Value\Authority\AuthenticatedAccount $operator, Identity $id): ClientCredential;

    /** @param array<array-key, mixed> $actions */
    public function issue(
        Value\Authority\AuthenticatedAccount $operator,
        Identity $account,
        Value\Authority\RoleScope $scope,
        array $actions,
        DateTimeImmutable $expiresAt,
    ): IssuedClientCredential;

    public function revoke(Value\Authority\AuthenticatedAccount $operator, Identity $credential): void;
}

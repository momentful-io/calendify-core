<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\RoleScope;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;

/** Restricted management snapshot; never a credential, digest or authentication decision. */
final readonly class ClientCredential
{
    /** @param list<string> $actions */
    public function __construct(
        public Identity $id,
        public Identity $account,
        public RoleScope $scope,
        public array $actions,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $revokedAt,
    ) {}
}

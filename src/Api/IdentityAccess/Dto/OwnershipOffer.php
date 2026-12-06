<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use DateTimeImmutable;

/** Private consent details; no email, names, private resource payload or original keys. */
final readonly class OwnershipOffer
{
    public function __construct(
        public Identity $id,
        public string $version,
        public string $state,
        public OwnershipTarget $target,
        public Identity $proposer,
        public Identity $recipient,
        public string $mode,
        public string $ownershipVersion,
        public string $resourceVersion,
        public ?OwnershipRole $role,
        public DateTimeImmutable $expiresAt,
        public ?RoleDefinition $grant = null,
        public bool $grantCurrent = true,
    ) {}
}

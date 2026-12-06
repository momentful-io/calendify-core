<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Mutation acknowledgement, not authority to read the child or its other memberships. */
final readonly class MembershipChangeResult
{
    public function __construct(
        public Identity $id,
        public string $collectionVersion,
        public ?string $contentVersion = null,
    ) {}
}

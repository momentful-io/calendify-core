<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class OwnershipProposalInput
{
    public function __construct(
        public string $ownershipVersion,
        public string $resourceVersion,
        public string $recipient,
        public string $mode = 'coown',
        public string $roleId = '',
        public string $roleVersion = '',
    ) {}
}

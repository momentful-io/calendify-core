<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

final readonly class OwnershipReconciliationInput
{
    public function __construct(
        public string $resourceVersion,
        public string $recipient,
        public string $roleId = '',
        public string $roleVersion = '',
    ) {}
}

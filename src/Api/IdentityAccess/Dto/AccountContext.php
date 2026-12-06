<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

/** One current human-account read for application identity and owner display defaults. */
final readonly class AccountContext
{
    public function __construct(public Account $identity, public AccountDisplay $display) {}
}

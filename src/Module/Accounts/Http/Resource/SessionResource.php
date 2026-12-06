<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use LogicException;
use SensitiveParameter;

final readonly class SessionResource
{
    public function __construct(
        #[SensitiveParameter] public string $access_token,
        public string $token_type,
        public string $expires_at,
        #[SensitiveParameter] public string $refresh_token,
        public string $refresh_expires_at,
    ) {}

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}

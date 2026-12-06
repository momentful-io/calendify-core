<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use LogicException;
use SensitiveParameter;

final readonly class PasswordResetInput
{
    public function __construct(
        #[SensitiveParameter] private string $token,
        #[SensitiveParameter] private string $password,
    ) {}

    public function token(): string
    {
        return $this->token;
    }

    public function password(): string
    {
        return $this->password;
    }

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

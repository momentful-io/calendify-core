<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use LogicException;
use SensitiveParameter;

final readonly class EmailConfirmationInput
{
    public function __construct(#[SensitiveParameter] private string $token) {}

    public function token(): string
    {
        return $this->token;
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

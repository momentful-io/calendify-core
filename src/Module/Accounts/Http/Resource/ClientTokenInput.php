<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use SensitiveParameter;

final readonly class ClientTokenInput
{
    public function __construct(#[SensitiveParameter] private string $credential) {}

    public function credential(): string
    {
        return $this->credential;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

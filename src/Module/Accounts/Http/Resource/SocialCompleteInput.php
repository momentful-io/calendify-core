<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;

final readonly class SocialCompleteInput
{
    public function __construct(#[SensitiveParameter] private string $code, #[SensitiveParameter] private string $state)
    {
        if (\strlen($code) > 2048 || \strlen($state) > 512) {
            throw new InvalidInput('request.invalid');
        }
    }

    public function code(): string
    {
        return $this->code;
    }

    public function state(): string
    {
        return $this->state;
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use SensitiveParameter;

/** Submitted challenge reference and answer for a specific human-authentication operation. */
final readonly class CaptchaAnswer
{
    public function __construct(
        #[SensitiveParameter] public string $challenge,
        #[SensitiveParameter] public string $answer,
    ) {}

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

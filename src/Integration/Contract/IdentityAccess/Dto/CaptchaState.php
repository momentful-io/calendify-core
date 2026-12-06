<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess\Dto;

use SensitiveParameter;

/** Internal short-lived protected record, never a transport response. */
final readonly class CaptchaState
{
    public function __construct(
        public string $purpose,
        public int $expiresAt,
        #[SensitiveParameter] public string $requester,
        #[SensitiveParameter] public string $answerHash,
        public CaptchaMedia $media,
    ) {}

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

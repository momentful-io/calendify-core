<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Credential\CaptchaPurpose;
use DateTimeImmutable;

/** Challenge-operation result containing its binding reference and safe presentation metadata. */
final readonly class CaptchaChallenge
{
    public function __construct(
        public string $id,
        public CaptchaPurpose $purpose,
        public DateTimeImmutable $expiresAt,
        public string $locale,
    ) {}
}

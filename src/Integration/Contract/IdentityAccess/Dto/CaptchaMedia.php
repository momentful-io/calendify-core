<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess\Dto;

use SensitiveParameter;

/** Immutable host presentation result for a challenge, exchanged without exposing its expected answer. */
final readonly class CaptchaMedia
{
    public function __construct(#[SensitiveParameter] public string $image) {}
}

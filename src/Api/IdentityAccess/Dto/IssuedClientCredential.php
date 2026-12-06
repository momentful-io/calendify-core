<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Dto;

use Calendify\Core\Api\IdentityAccess\Value\Credential\ClientSecret;
use DateTimeImmutable;

/** One-time machine credential delivery result and its management identity; never log the secret. */
final readonly class IssuedClientCredential
{
    public function __construct(public ClientSecret $secret, public DateTimeImmutable $expiresAt) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Credential;

use DateTimeImmutable;
use LogicException;
use SensitiveParameter;

/** Explicit token delivery only; never implicitly printed, serialized or placed in a session. */
final readonly class AccessToken
{
    public function __construct(#[SensitiveParameter] private string $wire, public DateTimeImmutable $expiresAt) {}

    public function reveal(): string
    {
        return $this->wire;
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

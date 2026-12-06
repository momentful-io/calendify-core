<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Network;

use Calendify\Core\Api\Exception\InvalidInput;
use SensitiveParameter;

/** Host adapter supplies its trusted client address, never an unchecked forwarding header. */
final readonly class ClientAddress
{
    private string $packed;

    public function __construct(#[SensitiveParameter] string $address)
    {
        $packed = @inet_pton($address);
        if (false === $packed) {
            throw new InvalidInput('client.invalid_address');
        }
        // IPv4 and its IPv6-mapped spelling use the same limiter bucket.
        $this->packed = 16 === \strlen($packed) && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff") ? substr(
            $packed,
            12,
        ) : $packed;
    }

    public function digest(#[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', "client-address.v1\0" . $this->packed, $key);
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

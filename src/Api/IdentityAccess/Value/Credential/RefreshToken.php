<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Credential;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use LogicException;
use SensitiveParameter;

/** Separate purpose/digest from confirmation, feed and machine credentials. */
final readonly class RefreshToken
{
    private function __construct(public Identity $selector, #[SensitiveParameter] private string $secret) {}

    public static function issue(): self
    {
        return new self(Identity::create(), rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    public static function parse(#[SensitiveParameter] string $wire): self
    {
        if (!preg_match('/\A([0-9a-f-]{36})\.([A-Za-z0-9_-]{42}[AEIMQUYcgkosw048])\z/', $wire, $parts)) {
            throw new InvalidInput('authentication.invalid_refresh');
        }

        return new self(Identity::fromString($parts[1]), $parts[2]);
    }

    public function reveal(): string
    {
        return $this->selector . '.' . $this->secret;
    }

    public function digest(string $purpose = 'native'): string
    {
        $domain = match ($purpose) {
            'native' => "calendify.refresh.v1\0",
            'api' => "calendify.api-refresh.v1\0",
            default => throw new InvalidInput('session.invalid_purpose'),
        };

        return hash('sha256', $domain . $this->selector->bytes() . "\0" . $this->secret, true);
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

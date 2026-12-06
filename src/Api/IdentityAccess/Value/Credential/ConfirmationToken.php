<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Credential;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Explicit reveal only; never a Stringable/JSON-serializable credential. */
final readonly class ConfirmationToken
{
    private function __construct(public Identity $selector, #[SensitiveParameter] private string $secret) {}

    public static function issue(): self
    {
        return new self(Identity::create(), rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    public static function parse(#[SensitiveParameter] string $wire): self
    {
        if (!preg_match('/\A([0-9a-f-]{36})\.([A-Za-z0-9_-]{42}[AEIMQUYcgkosw048])\z/', $wire, $parts)) {
            throw new InvalidInput('confirmation.invalid');
        }

        return new self(Identity::fromString($parts[1]), $parts[2]);
    }

    public function reveal(): string
    {
        return $this->selector . '.' . $this->secret;
    }

    public function digest(): string
    {
        return hash('sha256', "calendify.confirm.v1\0" . $this->selector->bytes() . "\0" . $this->secret, true);
    }

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

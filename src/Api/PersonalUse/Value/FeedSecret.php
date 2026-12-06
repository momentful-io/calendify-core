<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Value;

use Calendify\Core\Api\Exception\AuthenticationFailed;
use Calendify\Core\Api\Value\Identity;
use LogicException;
use SensitiveParameter;
use Symfony\Component\Uid\Uuid;

/** One-time read-only feed secret; never a login assertion, implicit string or serialized value. */
final readonly class FeedSecret
{
    private function __construct(public Identity $selector, #[SensitiveParameter] private string $secret) {}

    public static function issue(): self
    {
        return new self(
            Identity::fromString((string) Uuid::v4()),
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
        );
    }

    public static function parse(#[SensitiveParameter] string $wire): self
    {
        if (!preg_match(
            '/\Afc1\.([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\.([A-Za-z0-9_-]{42}[AEIMQUYcgkosw048])\z/',
            $wire,
            $parts,
        )) {
            throw new AuthenticationFailed('feed.unavailable');
        }

        return new self(Identity::fromString($parts[1]), $parts[2]);
    }

    public function reveal(): string
    {
        return 'fc1.' . $this->selector . '.' . $this->secret;
    }

    public function digest(): string
    {
        return hash('sha256', "calendify.feed.v1\0" . $this->selector->bytes() . "\0" . $this->secret, true);
    }

    /**
     * @return array<string,bool>
     */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('feed.serialization_forbidden');
    }
}

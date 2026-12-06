<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Value;

use Calendify\Core\Api\Exception\InvalidInput;
use JsonException;
use Stringable;
use Symfony\Component\Uid\Uuid;

/** Logical/public identity. Its representation does not select a SQL PK layout. */
final readonly class Identity implements Stringable
{
    private function __construct(private Uuid $value) {}

    public static function fromString(string $value): self
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $value) || !Uuid::isValid($value)) {
            throw new InvalidInput('identity.invalid');
        }

        return new self(Uuid::fromString($value));
    }

    public static function fromBytes(string $value): self
    {
        if (16 !== \strlen($value)) {
            throw new InvalidInput('identity.invalid_bytes');
        }

        $uuid = Uuid::fromBinary($value);
        if (!Uuid::isValid($uuid->toRfc4122())) {
            throw new InvalidInput('identity.invalid');
        }

        return new self($uuid);
    }

    public static function create(): self
    {
        return new self(Uuid::v7());
    }

    /**
     * Only for initial import allocation. Resolve existing external mappings first.
     *
     * @param array<array-key, mixed> $technicalTuple Immutable source namespace/type/technical ID; validated here
     *
     * @throws JsonException
     */
    public static function forSource(self $namespace, array $technicalTuple): self
    {
        if (!array_is_list($technicalTuple) || [] === $technicalTuple) {
            throw new InvalidInput('identity.invalid_source');
        }
        foreach ($technicalTuple as $part) {
            if (!\is_string($part) || '' === $part || \strlen($part) > 2048) {
                throw new InvalidInput('identity.invalid_source');
            }
        }
        $name = json_encode($technicalTuple, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return new self(Uuid::v5($namespace->value, $name));
    }

    public function bytes(): string
    {
        return $this->value->toBinary();
    }

    /** @return non-empty-string */
    public function __toString(): string
    {
        return $this->value->toRfc4122();
    }
}

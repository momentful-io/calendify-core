<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Value;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use LogicException;

/** Logical tuple only; owning actor, series membership and path access are application checks. */
final readonly class SelectionTarget
{
    private function __construct(
        public Identity $publication,
        public ?Identity $series = null,
        public ?string $originalKey = null,
        public ?Identity $run = null,
        public ?PlacementPath $path = null,
    ) {}

    /** Transport strings only; owning actor and current source admission remain Core operations. */
    public static function fromFields(
        string $publication,
        ?string $series = null,
        ?string $originalKey = null,
        ?string $run = null,
        ?string $path = null,
    ): self {
        $identity = Identity::fromString($publication);
        if (null === $series) {
            if (null !== $originalKey || null !== $run || null !== $path) {
                throw new InvalidInput('selection.invalid_target');
            }

            return self::publication($identity);
        }
        $rule = Identity::fromString($series);
        $original = $originalKey ?? throw new InvalidInput('selection.invalid_target');
        if (null === $run) {
            if (null !== $path) {
                throw new InvalidInput('selection.invalid_target');
            }

            return self::occurrence($identity, $rule, $original);
        }

        return self::personal(
            $identity,
            $rule,
            $original,
            Identity::fromString($run),
            PlacementPath::fromString($path ?? throw new InvalidInput('selection.invalid_target')),
        );
    }

    public static function publication(Identity $publication): self
    {
        return new self($publication);
    }

    public static function occurrence(Identity $publication, Identity $series, string $originalKey): self
    {
        self::checkOriginalKey($originalKey);

        return new self($publication, $series, $originalKey);
    }

    private static function checkOriginalKey(string $key): void
    {
        if (!preg_match('/\A[\x20-\x7e]{1,160}\z/', $key)) {
            throw new InvalidInput('selection.invalid_original_key');
        }
    }

    public static function personal(
        Identity $publication,
        Identity $series,
        string $originalKey,
        Identity $run,
        PlacementPath $path,
    ): self {
        self::checkOriginalKey($originalKey);

        return new self($publication, $series, $originalKey, $run, $path);
    }

    /** Stable presentation/map key; application operations always rederive the binary SQL key. */
    public function key(): string
    {
        return bin2hex($this->digest());
    }

    public function digest(): string
    {
        return hash(
            'sha256',
            json_encode($this->tuple(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            true,
        );
    }

    /** @return non-empty-list<string> Normative ordered hash input; never a client-supplied digest. */
    public function tuple(): array
    {
        if (null === $this->series) {
            return [(string) $this->publication];
        }
        if (null === $this->originalKey) {
            throw new LogicException('selection.inconsistent_target');
        }
        if (null === $this->run) {
            return [(string) $this->series, $this->originalKey];
        }
        if (null === $this->path) {
            throw new LogicException('selection.inconsistent_target');
        }

        return [(string) $this->run, (string) $this->path, (string) $this->series, $this->originalKey];
    }

    public function sameAs(self $other): bool
    {
        return (string) $this->publication === (string) $other->publication && $this->tuple() === $other->tuple();
    }
}

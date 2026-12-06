<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Value;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Value\Identity;
use Stringable;

/** Syntax only; Core operations additionally resolve current graph/access. */
final readonly class PlacementPath implements Stringable
{
    /** @param non-empty-list<Identity> $segments */
    private function __construct(public array $segments) {}

    public static function fromString(string $value): self
    {
        $parts = explode('/', $value);
        if (\strlen($value) > 295 || \count($parts) > 8) {
            throw new InvalidInput('selection.invalid_path');
        }
        $segments = array_map(Identity::fromString(...), $parts);

        return new self($segments);
    }

    public function __toString(): string
    {
        return implode('/', array_map(strval(...), $this->segments));
    }
}

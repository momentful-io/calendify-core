<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Image;

use Calendify\Core\Api\Exception\InvalidInput;
use LogicException;
use SensitiveParameter;

/** Finite GIF container framing only; no LZW/pixel decoder or unbounded stream.
 * @internal
 */
final class GifCursor
{
    private int $offset = 0;

    public function __construct(#[SensitiveParameter] private readonly string $bytes) {}

    public function position(): int
    {
        return $this->offset;
    }

    /** @phpstan-impure */
    public function subblocks(): void
    {
        while (0 !== ($length = $this->byte())) {
            $this->take($length);
        }
    }

    /** @phpstan-impure */
    public function byte(): int
    {
        return \ord($this->take(1));
    }

    /** @phpstan-impure */
    public function take(int $length): string
    {
        if ($length < 0 || $length > \strlen($this->bytes) - $this->offset) {
            throw new InvalidInput('media.invalid_gif');
        }
        $value = substr($this->bytes, $this->offset, $length);
        $this->offset += $length;

        return $value;
    }

    public function since(int $start): string
    {
        if ($start < 0 || $start > $this->offset) {
            throw new LogicException('media.invalid_gif_cursor');
        }

        return substr($this->bytes, $start, $this->offset - $start);
    }

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return array<string,never> */
    public function __serialize(): array
    {
        throw new LogicException('media.binary_serialization_forbidden');
    }
}

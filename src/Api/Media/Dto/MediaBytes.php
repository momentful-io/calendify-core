<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

use LogicException;
use SensitiveParameter;

/** Private bytes for authorized delivery or tracked original replacement; never a serializer input/path. */
final readonly class MediaBytes
{
    public function __construct(
        #[SensitiveParameter] private string $content,
        public string $mime,
        public int $width,
        public int $height,
    ) {}

    public function content(): string
    {
        return $this->content;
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

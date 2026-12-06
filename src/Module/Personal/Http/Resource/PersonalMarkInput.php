<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Personal\Http\Resource;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;

/** Closed logical tuple; no owner, digest, inferred anchor or permission fields. */
final readonly class PersonalMarkInput
{
    public function __construct(
        public string $publication,
        public string $kind,
        public bool $enabled,
        public ?string $series = null,
        public ?string $originalKey = null,
        public ?string $run = null,
        public ?string $path = null,
        public bool $includePublication = false,
    ) {
        if ($includePublication && ('like' !== $kind || $enabled)) {
            throw new InvalidInput('selection.invalid_clear_scope');
        }
    }

    public function target(): SelectionTarget
    {
        return SelectionTarget::fromFields(
            $this->publication,
            $this->series,
            $this->originalKey,
            $this->run,
            $this->path,
        );
    }
}

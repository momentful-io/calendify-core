<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use stdClass;

/** Common sparse fields: omitted members stay unchanged; structured values are replacements. */
abstract class AuthoredPatchInput
{
    public string $title;
    public ?string $summary;
    public ?string $body;
    public string $visibility;
    public string $state;
    /** @var array<string,mixed>|stdClass */
    public mixed $payload;
    /** @var list<string> Complete category UUID selection. */
    public ?array $categories;
    public ?string $mainCollection;
    public string $inheritanceMode;
}

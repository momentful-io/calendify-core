<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Publishing\Http\Resource;

use ApiPlatform\Metadata\ApiProperty;

/** Sparse collection update; entry time, people and location fields are not accepted. */
final class CollectionPatchInput extends AuthoredPatchInput
{
    #[ApiProperty(openapiContext: [
        'type' => 'string',
        'pattern' => '^[a-z0-9][a-z0-9-]{0,159}$',
        'maxLength' => 160,
        'description' => 'Collection-only identifier within its publisher. A rename removes the old speaking address; the UUID and UUID permalink remain stable. No alias history is created.',
    ])]
    public string $slug;
    public bool $propagateVisibility;
}

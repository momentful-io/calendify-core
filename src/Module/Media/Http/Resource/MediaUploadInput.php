<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Value\RightsDeclaration;
use SensitiveParameter;

final readonly class MediaUploadInput
{
    public function __construct(
        public string $request,
        #[SensitiveParameter] public string $base64,
        public RightsDeclaration $rights,
        public ?string $publisher = null,
    ) {}
}

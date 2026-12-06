<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Media\Value\RequiredAttribution;

final readonly class MediaViewResource
{
    public function __construct(
        public string $id,
        public string $slot,
        public string $locale,
        public string $alt,
        public ?string $caption,
        public ?string $credit,
        public string $license,
        public string $rightsHolder,
        public int $width,
        public int $height,
        public ?RequiredAttribution $requiredAttribution = null,
    ) {}

    public static function from(MediaView $view): self
    {
        return new self(
            (string) $view->id,
            $view->slot,
            $view->locale,
            $view->alt,
            $view->caption,
            $view->credit,
            $view->license,
            $view->rightsHolder,
            $view->width,
            $view->height,
            $view->requiredAttribution,
        );
    }
}

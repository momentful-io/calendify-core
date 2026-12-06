<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media\Http\Resource;

use Calendify\Core\Api\Media\Dto\MediaAttributionReview;

final readonly class MediaAttributionResource
{
    public function __construct(
        public string $id,
        public string $version,
        public string $sourceKind,
        public string $creator,
        public string $sourceUrl,
        public string $originalLicenseCode,
        public bool $reviewed,
        public bool $mayDeclare,
    ) {}

    public static function from(MediaAttributionReview $review): self
    {
        return new self(
            (string) $review->asset->id,
            $review->asset->version,
            $review->sourceKind,
            $review->creator,
            $review->sourceUrl,
            $review->originalLicenseCode,
            $review->reviewed,
            $review->mayDeclare,
        );
    }
}

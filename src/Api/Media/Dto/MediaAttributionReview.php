<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Media\Dto;

/** Current owner-only known provenance fields. No uploader, original locator or extension data.
 * MayDeclare/reviewed are presentation state, not current write/erasure authority.
 */
final readonly class MediaAttributionReview
{
    public function __construct(
        public MediaAsset $asset,
        public string $sourceKind,
        public string $creator,
        public string $sourceUrl,
        public string $originalLicenseCode,
        public bool $reviewed,
        public bool $mayDeclare,
    ) {}
}

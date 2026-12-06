<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\IdentityAccess\Dto\Publisher as PublisherDto;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Value\Identity;

/** Current authorized page display fields, including independently admitted contextual cover metadata. */
final readonly class PublicationProjection
{
    /** Supported inline projections; a null cover or empty categories still needs no extra permission. */
    public bool $mediaAvailable;
    public bool $facetsAvailable;

    /** @param array<string, string> $textLocales Effective language for each present field
     * @param list<Category> $categories Current assignments of this admitted publication only
     */
    public function __construct(
        public Identity $id,
        public string $type,
        public string $version,
        public bool $typeAvailable,
        public string $title,
        public ?string $summary,
        public ?string $body,
        public array $textLocales,
        public ?string $eventStatus,
        public ?string $spokenLocale,
        public ?PublisherDto $publisher,
        public ?Location $location = null,
        public ?string $liveStreamUrl = null,
        public ?MediaView $cover = null,
        public array $categories = [],
        public ?string $visibility = null,
        public ?int $subscriberCount = null,
        public ?string $locationType = null,
        public ?string $virtualLocationName = null,
        public ?string $virtualLocationUrl = null,
        public bool $bodyAvailable = true,
    ) {
        $this->mediaAvailable = true;
        $this->facetsAvailable = true;
    }
}

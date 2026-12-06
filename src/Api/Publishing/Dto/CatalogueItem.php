<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\IdentityAccess\Dto\Publisher;
use Calendify\Core\Api\Media\Dto\MediaView;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use Calendify\Core\Api\Value\Identity;

/** Current admitted identity and effective text; optional independently readable first appointment, no private owner/type payload. */
final readonly class CatalogueItem
{
    /** @param list<Category> $categories Current assignments of this admitted publication only. */
    public function __construct(
        public Identity $id,
        public string $kind,
        public ?string $type,
        public string $title,
        public ?string $summary,
        public ?string $titleLocale,
        public string $version,
        public array $categories = [],
        public ?Location $location = null,
        public ?OccurrenceTime $firstAppointment = null,
        public ?Publisher $publisher = null,
        public ?int $subscriberCount = null,
        public ?MediaView $cover = null,
        public ?string $locationType = null,
        public ?string $virtualLocationName = null,
        public ?string $virtualLocationUrl = null,
        public ?PublicationLink $mainCollection = null,
        public ?string $visibility = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;

/** Current readable known identity and title for cards, links and form selections. */
final readonly class PublicationPreview
{
    public function __construct(
        public Identity $id,
        public PublicationKind $kind,
        public string $type,
        public string $version,
        public string $title,
        public ?string $titleLocale,
        public bool $typeAvailable,
        public bool $personallyStartable,
    ) {}
}

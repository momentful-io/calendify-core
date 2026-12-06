<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Dto\AuthoredItem as PublicationDto;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Extension\Contract\Type\TypeDefinition;

/** A blind manager receives its authorized reference/version and independent capability hints.
 * Type-derived hints are withheld without read admission; commands check their own current authority.
 */
final readonly class PublicationEditingContext
{
    /** @param list<string> $recurrenceFrequencies
     * @param list<TypeDefinition> $creatableChildren
     */
    public function __construct(
        public Identity $id,
        public string $version,
        public ?string $title,
        public ?string $titleLocale,
        public ?string $type,
        public ?PublicationKind $kind,
        public ?string $visibility,
        public ?string $state,
        public bool $canPublish,
        public ?PublicationDto $preview = null,
        public bool $canEditWebsite = false,
        public bool $canEditLocation = false,
        public bool $canEditPeople = false,
        public bool $canEditCategories = false,
        public bool $canUseCategories = false,
        public bool $canDelete = false,
        public array $creatableChildren = [],
        public bool $canEditRooms = false,
        public bool $resolveRelativeFromContext = false,
        public array $recurrenceFrequencies = [],
        public bool $canEditRelations = false,
        public bool $canUploadPublisherMedia = false,
    ) {}
}

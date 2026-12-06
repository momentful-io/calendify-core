<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;

/** Current admitted identity/type hints, without publication text or private publisher metadata. */
final readonly class PublicationReference
{
    public function __construct(
        public Identity $id,
        public PublicationKind $kind,
        public string $type,
        public bool $typeAvailable,
        public bool $personallyStartable,
    ) {}
}

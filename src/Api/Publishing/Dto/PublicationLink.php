<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Api\Value\Identity;

/** Independently readable navigation identity/title; no related body, payload or private account. */
final readonly class PublicationLink
{
    public function __construct(
        public Identity $id,
        public PublicationKind $kind,
        public string $type,
        public ?string $title,
        public ?string $titleLocale,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Catalogue\PersonDetails;
use Calendify\Core\Api\Value\Identity;

/** Catalogue authority is checked before returning authored person details. */
final readonly class Person
{
    public function __construct(
        public Identity $id,
        public Identity $publisher,
        public string $version,
        public PersonDetails $details,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Catalogue\LocationDetails;
use Calendify\Core\Api\Value\Identity;

/** Operation result describing one admitted publisher-owned location and its aggregate revision. */
final readonly class Location
{
    public function __construct(
        public Identity $id,
        public Identity $publisher,
        public string $version,
        public LocationDetails $details,
    ) {}
}

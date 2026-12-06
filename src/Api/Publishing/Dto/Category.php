<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Publishing\Value\Catalogue\CategoryDetails;
use Calendify\Core\Api\Value\Identity;

/** Operation result describing one admitted category and its aggregate revision. */
final readonly class Category
{
    public function __construct(
        public Identity $id,
        public ?Identity $publisher,
        public string $version,
        public CategoryDetails $details,
    ) {}
}

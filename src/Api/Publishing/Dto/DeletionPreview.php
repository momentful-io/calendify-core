<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Current authorized technical plan; optional title/type metadata requires current read authority. */
final readonly class DeletionPreview
{
    public function __construct(
        public Identity $target,
        public DeletionPlan $plan,
        public ?string $title,
        public ?string $titleLocale = null,
        public ?string $type = null,
    ) {}
}

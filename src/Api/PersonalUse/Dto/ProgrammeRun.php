<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\Value\Identity;

/** Own participation/anchor; programme identity and title require independent current read access. */
final readonly class ProgrammeRun
{
    public function __construct(
        public Identity $id,
        public string $anchorDate,
        public string $timezone,
        public string $state,
        public ?Identity $programme,
        public ?string $title,
        public ?string $titleLocale,
        public ?int $currentDay = null,
        public ?int $spanDays = null,
        public ?string $endDate = null,
    ) {}
}

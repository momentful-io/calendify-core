<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Value\Identity;

/** Authored hints, not a projected occurrence or selectable performance. */
final readonly class ProgrammeOutlineItem
{
    public function __construct(
        public PublicationProjection $publication,
        public string $placementPath,
        public ?Identity $series,
        public ?int $programmeDay,
        public ?string $clock,
        public ?string $shape,
        public int $elapsedShiftSeconds,
        public bool $startDependent,
    ) {}
}

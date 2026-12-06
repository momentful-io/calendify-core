<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Export;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;
use DateTimeImmutable;

/** Current admitted display fields and stable logical identity; no storage or account data. */
final readonly class ExportEvent
{
    public function __construct(
        public SelectionTarget $target,
        public OccurrenceTime $time,
        public OccurrenceTime $original,
        public string $uid,
        public string $title,
        public ?string $description = null,
        public ?string $status = null,
        public ?string $location = null,
        public bool $recurring = false,
        public bool $typeAvailable = true,
        public ?DateTimeImmutable $updatedAt = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Dto;

use Calendify\Core\Api\PersonalUse\Value\SelectionTarget;
use Calendify\Core\Api\Publishing\Dto\PublicationProjection;
use Calendify\Core\Api\Temporal\Value\Occurrence\OccurrenceTime;

/** One authorized logical occurrence with its publication projection, exact target and displayed time. */
final readonly class OccurrenceItem
{
    public function __construct(
        public SelectionTarget $target,
        public OccurrenceTime $time,
        public PublicationProjection $publication,
        public ?string $temporalState = null,
    ) {}
}

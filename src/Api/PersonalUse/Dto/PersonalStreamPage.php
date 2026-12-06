<?php

declare(strict_types=1);

namespace Calendify\Core\Api\PersonalUse\Dto;

use Calendify\Core\Api\PersonalUse\Configuration\StreamProfile;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Dto\OccurrenceItem;
use Calendify\Core\Api\Temporal\Dto\OccurrenceQuery;

/** Private owner-bound occurrence page, without an editorial publication/header or hidden total. */
final readonly class PersonalStreamPage
{
    /** @param list<array{date:string,count:int}>|null $dayCounts Current readable/filtered window totals, absent unless requested
     * @param list<OccurrenceItem> $items
     * @param array<string,mixed> $filterOptions Current authorized window choices
     * @param array<string,ProgrammeRun> $programmeRuns Selected own current starts, keyed by public run UUID
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public string $dateFrom,
        public string $dateUntil,
        public string $timezone,
        public string $locale,
        public ?ReadPolicy $readPolicy = null,
        public ?StreamProfile $profile = null,
        public array $filterOptions = [],
        public ?string $temporalFilter = null,
        public ?OccurrenceQuery $query = null,
        public array $programmeRuns = [],
        public ?array $dayCounts = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Publishing\Dto;

use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;

/** Authorized authored programme outline returned by the outline operation, without creating a personal start. */
final readonly class ProgrammeOutline
{
    /** @param list<ProgrammeOutlineItem> $items
     * @param array<string,list<array{id:string,label:string}>> $filterOptions
     */
    public function __construct(
        public PublicationProjection $programme,
        public string $visibility,
        public int $subscriberCount,
        public array $items,
        public ?string $nextCursor,
        public string $locale,
        public ReadPolicy $readPolicy,
        public array $filterOptions = [],
    ) {}
}

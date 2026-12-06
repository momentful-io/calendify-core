<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Dto;

use Calendify\Core\Api\Value\Identity;

/** Mutation acknowledgement only; no current private publication fields. */
final readonly class ImportResult
{
    /** @param list<string> $warnings Opaque inheritance and retained event-link time-warning codes. */
    public function __construct(
        public Identity $id,
        public string $version,
        public string $sourceVersion,
        public bool $changed,
        public array $warnings = [],
    ) {}
}

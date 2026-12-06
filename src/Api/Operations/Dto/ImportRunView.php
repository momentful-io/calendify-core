<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Dto;

use Calendify\Core\Api\Value\Identity;

/** Recorded progress only; fully applied input does not yet mean source reconciliation succeeded. */
final readonly class ImportRunView
{
    /** @param list<string> $warnings Durable opaque completion warnings. */
    public function __construct(
        public Identity $id,
        public int $nextGraph,
        public int $graphCount,
        public string $sourceVersion,
        public string $state,
        public bool $inputComplete,
        public ?string $continuation,
        public array $warnings = [],
    ) {}
}

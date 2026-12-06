<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Dto;

/** Applied complete items only. This does not acknowledge missing-item reconciliation. */
final readonly class ImportDocumentResult
{
    /** @param list<ImportResult> $items */
    public function __construct(
        public array $items,
        public string $sourceVersion,
        public bool $inputComplete,
        public ?string $continuation,
    ) {}
}

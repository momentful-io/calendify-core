<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Dto;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Extension\Contract\Import\ImportBatch;

/** Reacquired bytes and normalized output are both immutable run inputs; bodies are not persisted. */
final readonly class ImportPlan
{
    public function __construct(
        public ImportBatch $batch,
        public string $manifestHash,
        public string $normalizationHash,
    ) {
        if (32 !== \strlen($manifestHash) || 32 !== \strlen($normalizationHash)) {
            throw new InvalidInput('import.invalid_manifest');
        }
    }
}

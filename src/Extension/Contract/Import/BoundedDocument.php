<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Import;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Operations\Importing\Configuration\ImportLimits;
use SensitiveParameter;

/** Exact acquired bytes and optional trusted parsing retain validated input limits.
 * Acquisition, credentials and networking belong to the adapter; Core validates all graphs.
 */
final readonly class BoundedDocument
{
    public function __construct(
        #[SensitiveParameter] public string $content,
        int $maximumBytes = 1048576,
        public ?ImportBatch $batch = null,
        public ImportLimits $limits = new ImportLimits(),
    ) {
        if ($maximumBytes < 1 || $maximumBytes > 16777216) {
            throw new InvalidInput('import.invalid_document_bound');
        }
        if (\strlen($content) > $maximumBytes) {
            throw new InvalidInput('import.document_too_large');
        }
    }
}

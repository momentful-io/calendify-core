<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Operations\Importing\Configuration;

use Calendify\Core\Api\Exception\InvalidInput;

/** Immutable declared input cardinality, independent of elapsed time or processing work. */
final readonly class ImportLimits
{
    /** Set the maximum admitted graph rows and their declared relationships. */
    public function __construct(public int $maxRows = 50000)
    {
        if ($maxRows < 1 || $maxRows > 100000) {
            throw new InvalidInput('import.invalid_document_limits');
        }
    }
}

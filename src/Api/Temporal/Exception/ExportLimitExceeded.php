<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Temporal\Exception;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** A complete scope was refused before display materialization; callers may narrow dates or filters. */
final class ExportLimitExceeded extends OperationFailed
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct(
            'export.limit_exceeded',
            failureKind: FailureKind::InvalidInput,
            failureCode: 'export.limit_exceeded',
        );
    }
}

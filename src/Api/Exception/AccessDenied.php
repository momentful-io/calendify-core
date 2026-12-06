<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

/** Safe field names only; current principals, resources and audit attribution stay internal. */
class AccessDenied extends OperationFailed
{
    /** @param list<string> $fields */
    public function __construct(
        string $message = 'access.denied',
        public readonly array $fields = [],
        Value\FailureKind $failureKind = Value\FailureKind::AccessDenied,
        string $failureCode = 'access.denied',
    ) {
        parent::__construct($message, failureKind: $failureKind, failureCode: $failureCode);
    }
}

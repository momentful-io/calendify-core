<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

use DomainException;
use Throwable;

/** A refused domain operation, compatible with existing DomainException catches. */
class OperationFailed extends DomainException implements Failure
{
    private readonly string $failureDetail;

    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly Value\FailureKind $failureKind = Value\FailureKind::Conflict,
        private readonly string $failureCode = 'operation.refused',
        ?string $detailCode = null,
    ) {
        $detailCode ??= $message;
        $this->failureDetail = preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $detailCode)
        && \strlen(
            $detailCode,
        ) <= 160 ? $detailCode : $failureCode;
        parent::__construct($message, $code, $previous);
    }

    public function kind(): Value\FailureKind
    {
        return $this->failureKind;
    }

    public function detailCode(): string
    {
        return $this->failureDetail;
    }

    public function publicCode(): string
    {
        return $this->failureCode;
    }
}

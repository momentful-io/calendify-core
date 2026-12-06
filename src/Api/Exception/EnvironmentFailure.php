<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

use RuntimeException;
use Throwable;

/** An infrastructure failure with a controlled public category and no diagnostic disclosure. */
final class EnvironmentFailure extends RuntimeException implements Failure
{
    private readonly string $failureDetail;

    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly Value\FailureKind $failureKind = Value\FailureKind::Internal,
        private readonly string $failureCode = 'internal.error',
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

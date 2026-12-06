<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

use InvalidArgumentException;
use Throwable;

/** A refused input value, compatible with existing InvalidArgumentException catches. */
final class InvalidInput extends InvalidArgumentException implements Failure
{
    private readonly string $failureDetail;

    /** @param list<string> $fields Safe field/parameter names, never rejected values. */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly Value\FailureKind $failureKind = Value\FailureKind::InvalidInput,
        private readonly string $failureCode = 'request.invalid',
        ?string $detailCode = null,
        public readonly array $fields = [],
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

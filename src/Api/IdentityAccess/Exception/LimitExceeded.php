<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Exception;

use Calendify\Core\Api\Exception\Failure;
use Calendify\Core\Api\Exception\Value\FailureKind;
use DateTimeImmutable;
use DomainException;

/** Rate-limit failure with a machine-readable retry instant, safe category and stable Library detail. */
final class LimitExceeded extends DomainException implements Failure
{
    public function __construct(public readonly DateTimeImmutable $retryAfter)
    {
        parent::__construct('security.temporarily_limited');
    }

    public function kind(): FailureKind
    {
        return FailureKind::RateLimited;
    }

    public function detailCode(): string
    {
        return 'security.temporarily_limited';
    }

    public function publicCode(): string
    {
        return 'request.rate_limited';
    }
}

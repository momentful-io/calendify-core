<?php

declare(strict_types=1);

namespace Calendify\Core\Api\Exception;

/** Unverified/currently invalid assertion; never carries an attributed principal or secret. */
final class AuthenticationFailed extends OperationFailed
{
    public function __construct(string $detailCode = 'authentication.no_longer_valid')
    {
        parent::__construct(
            $detailCode,
            failureKind: 'feed.unavailable' === $detailCode ? Value\FailureKind::NotFound
                : Value\FailureKind::Authentication,
            failureCode: 'feed.unavailable' === $detailCode ? 'resource.not_found' : 'authentication.invalid',
        );
    }
}

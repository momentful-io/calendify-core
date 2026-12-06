<?php

declare(strict_types=1);

namespace Calendify\Core\Extension\Contract\Time;

use Calendify\Core\Api\Exception\OperationFailed;
use Calendify\Core\Api\Exception\Value\FailureKind;

/** Time-provider contract version 0.1 uses authored rules, exceptions and current time data as preparation dependencies. */
final readonly class RuleProviderDefinition
{
    public function __construct(
        public string $key,
        public string $version,
        public string $payloadSchema,
        public string $contractVersion = '0.1',
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_-]*\.[a-z][a-z0-9_.-]{0,79}\z/', $key) || \strlen($key) > 96
            || !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/', $version)
            || !str_starts_with($payloadSchema, 'urn:')
            || '0.1' !== $contractVersion) {
            throw new OperationFailed(
                'time.incompatible_provider',
                failureKind: FailureKind::Unavailable,
                failureCode: 'capability.unavailable',
            );
        }
    }
}

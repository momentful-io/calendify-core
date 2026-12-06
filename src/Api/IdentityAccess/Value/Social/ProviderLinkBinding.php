<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Exception\Value\FailureKind;
use Calendify\Core\Api\Value\Identity;

/** Current-account proof has already been consumed; this intent awaits independent target identity. */
final readonly class ProviderLinkBinding
{
    public function __construct(public string $provider, public ?Identity $family, public string $accountVersion)
    {
        if (!preg_match('/\A[a-z][a-z0-9._-]{0,95}\z/', $provider)
            || !preg_match(
                '/\A[1-9][0-9]{0,19}\z/',
                $accountVersion,
            )) {
            throw new InvalidInput(
                'account.link_failed',
                failureKind: FailureKind::Conflict,
                failureCode: 'operation.refused',
            );
        }
    }

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

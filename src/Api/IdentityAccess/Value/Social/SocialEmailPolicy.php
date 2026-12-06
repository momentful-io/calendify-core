<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

/** Closed assurance policy for interpreting a provider's email evidence during human authentication. */
enum SocialEmailPolicy: string
{
    case Defer = 'defer';
    case RequireVerified = 'require_verified';
}

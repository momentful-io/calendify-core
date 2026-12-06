<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

/** Protected transport dispatch hint; each Core completion independently verifies authority. */
enum SocialFlow: string
{
    case Signin = 'signin';
    case AccountProof = 'account_proof';
    case AccountLink = 'account_link';
}

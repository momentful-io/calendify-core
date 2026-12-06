<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess\Value\Social;

/** Selects a supplied OAuth client adapter; independently installed provider identifiers remain open strings. */
enum SocialProviderType: string
{
    case Google = 'google';
    case Facebook = 'facebook';
    case GitHub = 'github';
}

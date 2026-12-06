<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use SensitiveParameter;

/** Optional protected transport capability; retain only an opaque Core account-intent reference. */
interface SocialAccountBrowserProvider extends SocialBrowserProvider
{
    public function authorizationForAccount(
        #[SensitiveParameter] string $state,
        #[SensitiveParameter] string $intent,
    ): Dto\ProviderAuthorization;
}

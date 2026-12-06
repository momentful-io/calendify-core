<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use SensitiveParameter;

/** Optional transport capability for a Core-verified registration challenge.
 * Store only a bound admission boolean; never a challenge answer, subject or contact.
 */
interface SocialSignupBrowserProvider extends SocialBrowserProvider
{
    /** Core calls this only after current registration CAPTCHA admission. */
    public function authorizationForSignup(#[SensitiveParameter] string $state): Dto\ProviderAuthorization;
}

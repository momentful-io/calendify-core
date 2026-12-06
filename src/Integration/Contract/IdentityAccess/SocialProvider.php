<?php

declare(strict_types=1);

namespace Calendify\Core\Integration\Contract\IdentityAccess;

use SensitiveParameter;

/** Trusted server-side code exchange only. This contract never grants a Calendify account/session. */
interface SocialProvider
{
    public function key(): string;

    /** External source kind for presentation, independent from the persistent namespace and handler. */
    public function type(): string;

    public function authorization(
        #[SensitiveParameter] string $state,
        bool $reauthenticate = false,
    ): Dto\ProviderAuthorization;

    /** Core consumes its current one-use browser/purpose-bound state before invoking this operation. */
    public function identity(
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] Dto\ProviderAuthorization $authorization,
    ): Dto\ProviderIdentity;
}

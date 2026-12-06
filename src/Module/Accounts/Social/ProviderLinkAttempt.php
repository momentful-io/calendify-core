<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderLinkBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use SensitiveParameter;

/** Private captured current-account/target-intent binding; never passed to anonymous state. @internal */
final readonly class ProviderLinkAttempt
{
    public function __construct(
        public AuthenticatedAccount $actor,
        public ProviderLinkBinding $binding,
        #[SensitiveParameter] public ProviderReauthenticationToken $token,
    ) {}

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

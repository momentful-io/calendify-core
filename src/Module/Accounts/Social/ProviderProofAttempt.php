<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Social;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderProofBinding;
use Calendify\Core\Api\IdentityAccess\Value\Social\ProviderReauthenticationToken;
use SensitiveParameter;

/** Captured private Core attempt; never an HTTP value or browser-session payload. @internal */
final readonly class ProviderProofAttempt
{
    public function __construct(
        public AuthenticatedAccount $actor,
        public ProviderProofBinding $binding,
        #[SensitiveParameter] public ProviderReauthenticationToken $token,
    ) {}

    /** @return array<string, bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }
}

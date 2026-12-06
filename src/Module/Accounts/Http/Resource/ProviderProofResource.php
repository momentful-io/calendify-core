<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Http\Resource;

use LogicException;
use SensitiveParameter;

/** Narrow one-use account-action proof. This is never an API access or refresh credential. */
final readonly class ProviderProofResource
{
    public function __construct(
        #[SensitiveParameter] public string $provider_proof,
        public string $purpose,
        public string $expires_at,
        public string $account_version,
    ) {}

    /** @return array<string,bool> */
    public function __debugInfo(): array
    {
        return ['sensitive' => true];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new LogicException('credential.serialization_forbidden');
    }
}

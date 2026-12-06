<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Value\Authority\SensitiveAccountAction;
use Calendify\Core\Api\Value\Identity;
use SensitiveParameter;

/** Account login-method inspection and current linked-provider proof for sensitive actions; signin/signup remain separate. */
interface ProviderProofInterface
{
    public function loginMethods(Value\Authority\AuthenticatedAccount $actor): Dto\AccountLoginMethods;

    public function begin(
        Value\Authority\AuthenticatedAccount $actor,
        Identity $link,
        SensitiveAccountAction $purpose,
        string $expectedVersion,
        Value\Network\ClientAddress $address,
    ): string;

    /** Native hosts also supply their current protected user; API callbacks retain their bound SQL family. */
    public function complete(
        string $provider,
        #[SensitiveParameter] string $code,
        Value\Network\ClientAddress $address,
        ?Value\Authority\AuthenticatedAccount $currentActor = null,
    ): Dto\ProviderProofGrant;
}

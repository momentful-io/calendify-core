<?php

declare(strict_types=1);

namespace Calendify\Core\Api\IdentityAccess;

use Calendify\Core\Api\IdentityAccess\Dto\AccountErasureResult;
use SensitiveParameter;

/** One confirmed SQL erasure, followed by external logging and file cleanup. */
interface AccountErasureInterface
{
    /** Current reauthentication and four-rule erasure. The result certifies the DB commit;
     * cleanupPending and logRecorded report independent external effects truthfully.
     *
     * @phpstan-impure
     */
    public function confirm(
        Value\Authority\AuthenticatedAccount $actor,
        #[SensitiveParameter] string $password,
        Value\Network\ClientAddress $address,
        #[SensitiveParameter] ?Value\Social\ProviderReauthenticationToken $providerProof = null,
    ): AccountErasureResult;
}

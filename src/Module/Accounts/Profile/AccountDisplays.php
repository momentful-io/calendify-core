<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\IdentityAccess\Dto\AccountDisplay;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Accounts\Payload\AccountPayloads;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Current owner projection within the operation-local read scope, using nonlocking autocommit SQL.
 * @internal
 */
final readonly class AccountDisplays
{
    public function __construct(private AccountStore $accountStore) {}

    /** @param array<string,mixed> $account */
    public function read(AuthenticatedAccount $actor, array $account): AccountDisplay
    {
        if ('user' !== $account['kind'] || null !== $actor->clientCredential) {
            throw new AuthorizationDenied($account['authority'], 'account.settings');
        }
        $row = $this->accountStore->display((string) $account['id']);
        $payloads = new AccountPayloads();

        return new AccountDisplay(
            $actor->id,
            (string) $row['username'],
            (string) $row['version'],
            (string) $row['display_name'],
            $payloads->preferences($payloads->data((string) $row['preferences'], 'preferences')),
            null !== $row['avatar_asset_id'],
        );
    }
}

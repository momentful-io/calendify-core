<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\IdentityAccess\Dto\AccountSettings;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Module\Accounts\Payload\AccountPayloads;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** Owner-only settings under current account admission. Read callers use nonlocking autocommit scope; writes own their transaction.
 * @internal
 */
final readonly class AccountSettingsWorkflow
{
    private AccountPayloads $payloads;

    public function __construct(private AccountStore $accountStore)
    {
        $this->payloads = new AccountPayloads();
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed>|null $row
     */
    public function read(AuthenticatedAccount $actor, array $account, ?array $row = null): AccountSettings
    {
        $this->owner($actor, $account);
        $row ??= $this->accountStore->settings((string) $account['id']);
        $payloads = $this->payloads;
        $website = (string) ($row['website'] ?? '');

        return new AccountSettings(
            $actor->id,
            (string) $row['version'],
            (string) $row['display_name'],
            (string) $row['profile_visibility'],
            $payloads->preferences($payloads->data((string) $row['preferences'], 'preferences')),
            (string) ($row['biography'] ?? ''),
            '' === $website ? null : $website,
            null !== $row['avatar_asset_id'],
        );
    }

    /** @param array<string, mixed> $account */
    private function owner(AuthenticatedAccount $actor, array $account): void
    {
        if ('user' !== $account['kind'] || null !== $actor->clientCredential) {
            throw new AuthorizationDenied($account['authority'], 'account.settings');
        }
    }
}

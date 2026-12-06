<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Profile;

use Calendify\Core\Api\IdentityAccess\Dto\AccountProfile;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Accounts\Persistence\AccountStore;
use Calendify\Core\Shared\Log\OperationLog;

/** Profile audience is independent of editorial grants, publisher membership and personal state.
 * @internal
 */
final readonly class AccountProfiles
{
    public function __construct(
        private OperationLog $operationLog,
        private CurrentAccount $currentAccount,
        private AccountStore $accountStore,
        private PublisherAccess $publisherAccess,
    ) {}

    public function read(?AuthenticatedAccount $actor, Identity $id): ?AccountProfile
    {
        $account = null === $actor ? null : ($this->currentAccount)->read($actor);
        $row = $this->accountStore->profileMetadata($id);
        if (!$this->visible($row, $account, $actor)) {
            $this->operationLog->denied('account.profile_read', $account['authority'] ?? null, $id);

            return null;
        }
        $text = $this->accountStore->profileText((string) $row['id'], (string) $row['profile_visibility']);
        if (false === $text) {
            $this->operationLog->denied('account.profile_read', $account['authority'] ?? null, $id);

            return null;
        }

        return new AccountProfile(
            $id,
            (string) $text['display_name'],
            (string) $row['profile_visibility'],
            (string) $row['version'],
            (string) ($text['biography'] ?? ''),
            null === $text['website'] ? null : (string) $text['website'],
            null !== $row['avatar_asset_id'],
            (string) $row['kind'],
        );
    }

    /** @param array<string, mixed>|false $row
     * @param array<string, mixed>|null $account
     *
     * @phpstan-assert-if-true =array<string, mixed> $row
     */
    public function visible(array|false $row, ?array $account, ?AuthenticatedAccount $actor): bool
    {
        if (false === $row || !$this->eligible($row)) {
            return false;
        }
        if ('managed' === $row['kind']) {
            return $this->publisherAccess->readable(
                $row + ['visibility' => $row['profile_visibility']],
                $account['authority'] ?? null,
            );
        }
        if ('public' === $row['profile_visibility']) {
            return true;
        }
        if (!$this->human($account, $actor)) {
            return false;
        }

        return (string) $account['id'] === (string) $row['id'] || 'registered' === $row['profile_visibility'];
    }

    /** Admit only active managed identities and confirmed human profiles.
     * @param array<string,mixed> $row
     */
    private function eligible(array $row): bool
    {
        return 'active' === $row['state'] && in_array($row['kind'], ['user', 'managed'], true)
            && ('managed' === $row['kind'] || null !== $row['activated_at']);
    }

    /** @param array<string, mixed>|null $account
     * @phpstan-assert-if-true array<string, mixed> $account
     */
    private function human(?array $account, ?AuthenticatedAccount $actor): bool
    {
        return null !== $account && 'user' === $account['kind'] && null === $actor?->clientCredential;
    }
}

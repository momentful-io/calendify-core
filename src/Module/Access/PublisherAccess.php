<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Module\Access\Persistence\RoleGrants;

/** Publisher metadata policy is independent of publication visibility and permissions.
 * @internal
 */
final readonly class PublisherAccess
{
    public function __construct(private RoleGrants $roleGrants) {}

    /**
     * @param array<string, mixed> $row Metadata only, before name hydration
     * @param array<string, true>|null $privateScopes Optional current exact-action batch facts
     */
    public function readable(array $row, ?AccountAuthority $account, ?array $privateScopes = null): bool
    {
        $id = (string) $row['id'];
        if (null !== $account && !$account->permits('publisher.read', $id)
            && !$account->permits(
                CoreAction::PublisherReadPrivate->value,
                $id,
            )) {
            return false;
        }
        if ('public' === $row['visibility']) {
            return true;
        }
        if (null === $account) {
            return false;
        }

        return 'registered' === $row['visibility'] || $this->privateRead($account, $id, $privateScopes);
    }

    /** @param array<string, true>|null $scopes */
    private function privateRead(AccountAuthority $account, string $id, ?array $scopes): bool
    {
        if (!$account->permits(CoreAction::PublisherReadPrivate->value, $id)) {
            return false;
        }

        return null === $scopes ? ($this->roleGrants)->allows($account->id, CoreAction::PublisherReadPrivate->value, $id)
            : isset($scopes['global']) || isset($scopes['publisher:' . $id]);
    }
}

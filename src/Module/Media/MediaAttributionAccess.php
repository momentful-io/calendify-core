<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Media;

use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\CoreAction;
use Calendify\Core\Api\IdentityAccess\Value\Authority\OwnershipTarget;
use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\OwnershipQueries;
use Calendify\Core\Shared\Security\AuthorizationDenied;

/** A current human genuine owner reviews necessary retention; editorial/client grants cannot.
 * @internal
 */
final readonly class MediaAttributionAccess
{
    public function __construct(private OwnershipQueries $ownershipQueries) {}

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $asset
     */
    public function require(AuthenticatedAccount $actor, array $account, array $asset, bool $write = false): void
    {
        $identity = Identity::fromBytes((string) $asset['public_uuid']);
        if ('user' !== $account['kind'] || null !== $actor->clientCredential
            || !$this->owned(
                $identity,
                $account,
                $asset,
                $write,
            )) {
            throw new AuthorizationDenied($account['authority'], CoreAction::MediaManage->value, $identity, 'resource.not_found');
        }
    }

    /** @param array<string,mixed> $account
     * @param array<string,mixed> $asset
     */
    private function owned(Identity $identity, array $account, array $asset, bool $write): bool
    {
        $owners = $this->ownershipQueries;
        $scope = $owners->scope(new OwnershipTarget('media', $identity), (string) $asset['id'], $write);
        if (false === $scope || !(bool) $scope['resolved']) {
            return false;
        }

        return $owners->member((string) $scope['id'], (string) $account['id'])
            || (null !== $asset['publisher_id']
                && $owners->publisherOwner(
                    (string) $asset['publisher_id'],
                    (string) $account['id'],
                ));
    }
}

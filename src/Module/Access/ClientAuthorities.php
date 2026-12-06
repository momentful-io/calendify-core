<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access;

use Calendify\Core\Api\Exception\AuthenticationFailed as AuthenticationDenied;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AccountAuthority;
use Calendify\Core\Api\IdentityAccess\Value\Authority\AuthenticatedAccount;
use Calendify\Core\Api\IdentityAccess\Value\Authority\ClientGrant;
use Calendify\Core\Api\Value\Identity;

/** SQL UTC is the authoritative credential-expiry clock, rechecked in every protected operation.
 * @internal
 */
final readonly class ClientAuthorities
{
    public function __construct(
        private SessionAuthorities $sessionAuthorities,
        private Persistence\SecurityQueries $securityQueries,
    ) {}

    /** @param array<string, mixed> $account */
    public function current(array $account, AuthenticatedAccount $actor, bool $write = true): AccountAuthority
    {
        if (null === $actor->clientCredential) {
            if ('user' !== $account['kind']) {
                throw new AuthenticationDenied();
            }
            if (null !== $actor->sessionFamily) {
                $this->sessionAuthorities->requireLive((string) $account['id'], $actor, $write);
            }

            return new AccountAuthority((string) $account['id'], uuid: $actor->id);
        }
        if ('integration' !== $account['kind']) {
            throw new AuthenticationDenied();
        }

        return new AccountAuthority(
            (string) $account['id'],
            $this->grant((string) $account['id'], $actor->clientCredential, $actor->securityVersion, $write),
            $actor->id,
        );
    }

    private function grant(string $account, Identity $credential, string $securityVersion, bool $write): ClientGrant
    {
        $row = $this->securityQueries->currentClientGrant($credential, $account, $write);
        if (!$this->live($row, $securityVersion)) {
            throw new AuthenticationDenied();
        }
        $actions = array_map(static fn(mixed $value): string => (string) $value,
            $this->securityQueries->clientActions($row));
        if ([] === $actions || \count($actions) > 64) {
            throw new AuthenticationDenied();
        }

        return new ClientGrant(
            $credential, null === $row['publisher_id'] ? null : (string) $row['publisher_id'],
            null === $row['publication_id'] ? null : (string) $row['publication_id'], $actions,
        );
    }

    /**
     * @param array<string,mixed>|false $row
     *
     * @phpstan-assert-if-true array<string,mixed> $row
     */
    private function live(array|false $row, string $securityVersion): bool
    {
        return false !== $row && null === $row['revoked_at'] && (bool) $row['live']
            && (string) $row['security_version'] === $securityVersion;
    }
}

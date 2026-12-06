<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Identity;

use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Shared\Installation\InstallationGuard;
use SensitiveParameter;

/** Internal pending-account state. All callers hold the installation/account locks.
 * @internal
 */
final readonly class AccountReservations
{
    public function __construct(private InstallationGuard $installationGuard, private AccountQueries $accountQueries) {}

    public function guardPolicy(): void
    {
        $this->installationGuard->check();
    }

    /** @return list<array<string, mixed>> */
    public function conflicts(string $usernameKey, #[SensitiveParameter] string $emailKey): array
    {
        return $this->accountQueries->reservationConflicts($usernameKey, $emailKey);
    }

    /** @param array<string, mixed> $account */
    public function isLocalReservation(array $account): bool
    {
        return (bool) $account['reservation_eligible'] && 'user' === $account['kind'] && 'pending' === $account['state']
            && null === $account['activated_at']
            && null !== $account['pending_until']
            && !$this->hasRetainedState((string) $account['id']);
    }

    private function hasRetainedState(string $account): bool
    {
        return $this->accountQueries->hasRetainedState($account);
    }
}

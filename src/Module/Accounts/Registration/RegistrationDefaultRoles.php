<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Accounts\Registration;

use Calendify\Core\Api\Value\Identity;
use Calendify\Core\Module\Accounts\Persistence\AccountQueries;
use Calendify\Core\Shared\Log\OperationLog;
use DateTimeImmutable;

/** Called after the pending account/action guards; configured defaults resolve to current locked catalogue identities.
 * @internal
 */
final readonly class RegistrationDefaultRoles
{
    public function __construct(private OperationLog $operationLog, private AccountQueries $accountQueries) {}

    public function assign(string $account, DateTimeImmutable $now, ?Identity $actor = null): void
    {
        foreach ($this->selected() as $role) {
            $existing = $this->accountQueries->existingGlobalRole($account, $role);
            if (false !== $existing) {
                continue;
            }
            $id = Identity::create();
            $this->accountQueries->insertDefaultRole($id, $account, $role);
            $this->operationLog->record('roles.assign_default', 'success', $now, $actor, $id);
        }
    }

    /** @return list<array<string, mixed>> */
    public function selected(): array
    {
        $rows = $this->accountQueries->registrationDefaultRoles();

        return $rows;
    }
}

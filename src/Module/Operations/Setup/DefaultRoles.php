<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Operations\Setup;

use Calendify\Core\Module\Access\Configuration\RoleRules;
use Calendify\Core\Shared\Installation\Persistence\InstallationQueries;
use Doctrine\DBAL\Connection;

/** Explicit installation maintenance only; existing identities and assignments are preserved.
 * @internal
 */
final class DefaultRoles
{
    public function __construct(
        private readonly RoleRules $roleRules,
        private readonly InstallationQueries $installationQueries,
    ) {}

    /** @return array<string,list<string>> */
    public function definitions(): array
    {
        return RoleRules::builtins();
    }

    /** Shared installation participant signature; SQL uses the explicitly injected installation queries.
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function install(Connection $connection): void
    {
        $store = $this->installationQueries;
        foreach ($this->roleRules->keys() as $key) {
            $store->ensureRole($key);
        }
    }
}

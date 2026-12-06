<?php

declare(strict_types=1);

namespace Calendify\Core\Tests\Fixtures\Access;

use Calendify\Core\Module\Access\Configuration\RoleRules;

/** Test preparation only; independent fixture configurations without product policy mutation APIs. */
final class SyntheticRoleRules extends RoleRules
{
    /** Remove selected grants from this synthetic deployment without altering assignments.
     * @param list<string> $actions
     */
    public function withoutActions(array $actions): void
    {
        foreach ($this->keys() as $key) {
            $this->define($key, array_values(array_diff($this->permissions($key), $actions)));
        }
    }

    /** @param list<string> $permissions */
    public function define(string $key, array $permissions): void
    {
        $permissions = array_values(array_unique($permissions));
        sort($permissions, SORT_STRING);
        $this->roles[$key] = $permissions;
    }

    /** Return configured permissions for preservation assertions.
     * @return array<string,list<string>>
     */
    public function matrix(): array
    {
        return $this->roles;
    }

    /** @param list<string> $keys */
    public function selectDefaults(array $keys): void
    {
        $this->defaults = $keys;
    }

    public function remove(string $key): void
    {
        unset($this->roles[$key]);
    }
}

<?php

declare(strict_types=1);

namespace Calendify\Core\Module\Access\Persistence;

use Calendify\Core\Module\Access\Configuration\RoleRules;

/** @internal */
final class ConfiguredRoles
{
    /** @param array<string,mixed>|false $row
     * @return array<string,mixed>|false
     */
    public static function project(RoleRules $rules, array|false $row): array|false
    {
        if (false === $row || !in_array($row['role_key'], $rules->keys(), true)) {
            return false;
        }
        $row['version'] = $rules->version($row['role_key']);

        return $row;
    }
}

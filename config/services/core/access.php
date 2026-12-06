<?php

declare(strict_types=1);
use Calendify\Core\Module\Access\Configuration\RoleRules;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Configured roles and default role grants. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.module.access.configuration.rolerules', RoleRules::class)
        ->args(
            [
                $config['access']['roles'],
                $config['access']['default_roles'],
                \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator('calendify.type'),
            ],
        )->factory([RoleRules::class, 'forTypes']);
};

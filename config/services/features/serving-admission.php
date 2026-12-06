<?php

declare(strict_types=1);
use Calendify\Core\Module\Operations\Http\BeforeServing;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Request admission for routes that serve Core state (serving_admission.enabled). */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set(
            'calendify.core.module.operations.http.beforeserving',
            BeforeServing::class,
        )->args(['$routePrefixes' => $config['serving_admission']['route_prefixes']]);
};

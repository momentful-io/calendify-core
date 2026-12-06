<?php

declare(strict_types=1);
use Calendify\Core\Module\Operations\Configuration\ApiPolicy;
use Calendify\Core\Shared\Http\ApiRoutes;
use Calendify\Core\Shared\Http\ResourceMetadata;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Core resource metadata and routes inside an API Platform host, also when the Core REST API is disabled. */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services
        ->set('calendify.core.module.operations.configuration.apipolicy', ApiPolicy::class)->args(
            [
                '$enabled' => $config['enabled'],
                '$humanSessions' => $config['human_sessions'],
                '$limits' => $config['limits'] ?? [],
            ],
        );
    $services
        ->set('calendify.core.shared.http.resourcemetadata', ResourceMetadata::class)->args(
            [
                '$inner' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.http.resourcemetadata.inner',
                ),
                '$enabled' => $config['enabled'],
                '$prefix' => $config['prefix'],
            ],
        )->decorate('api_platform.metadata.resource.metadata_collection_factory', priority: -5);
    $services
        ->set('calendify.core.shared.http.apiroutes', ApiRoutes::class)->args(
            ['$enabled' => $config['enabled'], '$prefix' => $config['prefix']],
        )->tag('routing.loader');
};

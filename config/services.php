<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Load all Core service definitions in a fixed order; the order also fixes the order of tagged services.
 *
 * services/core/      always loaded: public and configured services, one file per area
 * services/features/  loaded only when the condition below enables the capability
 * services/http/      loaded only when the Core REST API is enabled, one file per area
 * services/internal/  always loaded: private building blocks that need no configuration, one file per area
 *
 * @param array<string, mixed> $config the processed calendify_core configuration
 */
return static function (array $config, ContainerConfigurator $container, ContainerBuilder $builder): void {
    $directory = __DIR__ . '/services';
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    foreach (['configuration', 'shared', 'access', 'extensions', 'accounts', 'operations', 'publishing', 'personal', 'catalogue', 'calendar'] as $area) {
        (require $directory . '/core/' . $area . '.php')($services, $config);
    }
    (require $directory . '/core/library.php')($container);
    (require $directory . '/core/importing.php')($container, $config);

    if ($config['serving_admission']['enabled']) {
        (require $directory . '/features/serving-admission.php')($services, $config);
    }
    if ($config['exports']['enabled'] || $config['personal_stream_reader']['enabled'] || $config['foreground_notifications']['enabled']) {
        (require $directory . '/features/personal-evaluation.php')($container, $config);
    }
    if ($config['foreground_notifications']['enabled']) {
        (require $directory . '/features/foreground-notifications.php')($container, $config['foreground_notifications']);
    }
    if ($config['exports']['enabled']) {
        (require $directory . '/features/exports.php')($container, $config);
    }
    if ($config['client_credentials']['enabled']) {
        (require $directory . '/features/client-credentials.php')($container, $config);
    }
    if ($config['accounts']['enabled']) {
        (require $directory . '/features/accounts.php')($container, $config['accounts']);
    }
    if ($config['calendar_reader']['enabled']) {
        (require $directory . '/features/calendar-reader.php')(
            $container,
            $config['calendar_reader'],
            $config['visibility_inheritance_scope'],
            $config['discovery_sections'],
            $config['default_locale'],
            $config['catalogue_total_cap'],
        );
    }
    if ($config['personal_stream_reader']['enabled']) {
        (require $directory . '/features/personal-stream-reader.php')($container, $config['personal_stream_reader']);
    }
    if ($config['media']['enabled']) {
        (require $directory . '/features/media.php')(
            $container,
            $config['media'],
            $config['visibility_inheritance_scope'],
            $config['accounts']['security_directory'],
        );
    }
    if ($config['erasure']['enabled']) {
        (require $directory . '/features/erasure.php')($container, $config);
    }

    $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];
    $apiPlatform = \is_array($bundles) && \in_array('ApiPlatform\Symfony\Bundle\ApiPlatformBundle', $bundles, true);
    if (!$apiPlatform && $config['api']['enabled']) {
        throw new InvalidArgumentException(
            'Enable ApiPlatformBundle before enabling the Core HTTP capability [api.api_platform_required].',
        );
    }
    if ($apiPlatform) {
        (require $directory . '/features/api-platform.php')($container, $config['api']);
    }
    if ($apiPlatform && $config['api']['enabled']) {
        foreach (glob($directory . '/http/*.php') ?: [] as $file) {
            (require $file)($container, $config['api']);
        }
    }

    foreach (glob($directory . '/internal/*.php') ?: [] as $file) {
        (require $file)($container);
    }
};

<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// Optional host read capability, separate from registering the two type providers.
return static function (ContainerConfigurator $container): void {
    $container->extension('calendify_core', [
        'personal_stream_reader' => [
            'enabled' => true,
            'cursor_key' => '%env(CALENDIFY_CALENDAR_CURSOR_KEY)%',
        ],
    ]);
};

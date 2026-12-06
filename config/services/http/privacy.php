<?php

declare(strict_types=1);

use Calendify\Core\Module\Privacy\Http\State\ErasureConfirmationProcessor;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the privacy area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.privacy.http.state.erasureconfirmationprocessor', ErasureConfirmationProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ErasureConfirmationProcessor::class]);
};

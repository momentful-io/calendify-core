<?php

declare(strict_types=1);

use Calendify\Core\Module\Media\Http\MediaPreconditions;
use Calendify\Core\Module\Media\Http\State\MediaAssetProcessor;
use Calendify\Core\Module\Media\Http\State\MediaAssetProvider;
use Calendify\Core\Module\Media\Http\State\MediaContextProcessor;
use Calendify\Core\Module\Media\Http\State\MediaContextProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the media area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.media.http.state.mediaassetprocessor', MediaAssetProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.media.http.mediapreconditions')])->tag('api_platform.state_processor', ['key' => MediaAssetProcessor::class]);
    $services->set('calendify.core.module.media.http.state.mediaassetprovider', MediaAssetProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.media.http.mediapreconditions')])->tag('api_platform.state_provider', ['key' => MediaAssetProvider::class]);
    $services->set('calendify.core.module.media.http.state.mediacontextprocessor', MediaContextProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate'), '$accountState' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.http.accountsettingspreconditions')])->tag('api_platform.state_processor', ['key' => MediaContextProcessor::class]);
    $services->set('calendify.core.module.media.http.state.mediacontextprovider', MediaContextProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => MediaContextProvider::class]);
    $services->set('calendify.core.module.media.http.mediapreconditions', MediaPreconditions::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
};

<?php

declare(strict_types=1);

use Calendify\Core\Module\Catalogue\Http\State\CatalogueOccurrencesProvider;
use Calendify\Core\Module\Catalogue\Http\State\CataloguePageProvider;
use Calendify\Core\Module\Catalogue\Http\State\DiscoveryPageProvider;
use Calendify\Core\Module\Catalogue\Http\State\ProgrammeOutlineProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the catalogue area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.catalogue.http.state.cataloguepageprovider', CataloguePageProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => CataloguePageProvider::class]);
    $services->set('calendify.core.module.catalogue.http.state.discoverypageprovider', DiscoveryPageProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => DiscoveryPageProvider::class]);
    $services->set('calendify.core.module.catalogue.http.state.programmeoutlineprovider', ProgrammeOutlineProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ProgrammeOutlineProvider::class]);

    $services->set('calendify.core.module.catalogue.http.state.catalogueoccurrencesprovider', CatalogueOccurrencesProvider::class)->args(['$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.temporal.configuration.readlimits'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => CatalogueOccurrencesProvider::class]);
};

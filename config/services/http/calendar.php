<?php

declare(strict_types=1);

use Calendify\Core\Module\Calendar\Http\OccurrenceResponses;
use Calendify\Core\Module\Calendar\Http\Serializer\JsonOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\Serializer\XmlOccurrencePageEncoder;
use Calendify\Core\Module\Calendar\Http\State\CollectionOccurrencesProvider;
use Calendify\Core\Module\Calendar\Http\State\SeriesOccurrencesProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the calendar area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();

    $services->set('calendify.core.module.calendar.http.occurrenceresponses', OccurrenceResponses::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$json' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.serializer.jsonoccurrencepageencoder'), '$xml' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.serializer.xmloccurrencepageencoder')]);
    $services->set('calendify.core.module.calendar.http.serializer.jsonoccurrencepageencoder', JsonOccurrencePageEncoder::class);
    $services->set('calendify.core.module.calendar.http.serializer.xmloccurrencepageencoder', XmlOccurrencePageEncoder::class);
    $services->set('calendify.core.module.calendar.http.state.collectionoccurrencesprovider', CollectionOccurrencesProvider::class)->args(['$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.temporal.configuration.readlimits'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => CollectionOccurrencesProvider::class]);

    $services->set('calendify.core.module.calendar.http.state.seriesoccurrencesprovider', SeriesOccurrencesProvider::class)->args(['$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.temporal.configuration.readlimits'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => SeriesOccurrencesProvider::class]);
};

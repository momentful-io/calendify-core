<?php

declare(strict_types=1);

use Calendify\Core\Module\Importing\Http\ImportDocumentDecoder;
use Calendify\Core\Module\Importing\Http\ImportGraphDecoder;
use Calendify\Core\Module\Importing\Http\State\BulkImportProcessor;
use Calendify\Core\Module\Importing\Http\State\ImportRunProcessor;
use Calendify\Core\Module\Importing\Http\State\ImportRunProvider;
use Calendify\Core\Module\Importing\Http\State\ImportSourceProcessor;
use Calendify\Core\Module\Importing\Http\State\ImportSourceProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the importing area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.importing.http.state.bulkimportprocessor', BulkImportProcessor::class)->private()->autowire()->autoconfigure()->args(['$decoder' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.importing.http.importgraphdecoder'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$errors' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apierrors')])->tag('api_platform.state_processor', ['key' => BulkImportProcessor::class]);
    $services->set('calendify.core.module.importing.http.importdocumentdecoder', ImportDocumentDecoder::class)->private()->autowire()->autoconfigure()->args(['$graphs' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.importing.http.importgraphdecoder')]);
    $services->set('calendify.core.module.importing.http.importgraphdecoder', ImportGraphDecoder::class)->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.importing.http.state.importrunprocessor', ImportRunProcessor::class)->private()->autowire()->autoconfigure()->args(['$decoder' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.importing.http.importdocumentdecoder'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ImportRunProcessor::class]);
    $services->set('calendify.core.module.importing.http.state.importrunprovider', ImportRunProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ImportRunProvider::class]);
    $services->set('calendify.core.module.importing.http.state.importsourceprocessor', ImportSourceProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ImportSourceProcessor::class]);
    $services->set('calendify.core.module.importing.http.state.importsourceprovider', ImportSourceProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ImportSourceProvider::class]);
};

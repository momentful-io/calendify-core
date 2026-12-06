<?php

declare(strict_types=1);

use Calendify\Core\Module\Personal\Http\State\FavoriteSessionsExportProvider;
use Calendify\Core\Module\Personal\Http\State\FavoriteSessionsProvider;
use Calendify\Core\Module\Personal\Http\State\FeedCredentialsState;
use Calendify\Core\Module\Personal\Http\State\ForegroundNotificationProcessor;
use Calendify\Core\Module\Personal\Http\State\PersonalMarkProcessor;
use Calendify\Core\Module\Personal\Http\State\PersonalMarkProvider;
use Calendify\Core\Module\Personal\Http\State\PersonalStreamProvider;
use Calendify\Core\Module\Personal\Http\State\PrivateFeedProvider;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunExportProvider;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunProcessor;
use Calendify\Core\Module\Personal\Http\State\ProgrammeRunProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API adapters of the personal area. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.personal.http.state.foregroundnotificationprocessor', ForegroundNotificationProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ForegroundNotificationProcessor::class]);
    $services->set('calendify.core.module.personal.http.state.personalmarkprocessor', PersonalMarkProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => PersonalMarkProcessor::class]);
    $services->set('calendify.core.module.personal.http.state.personalmarkprovider', PersonalMarkProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => PersonalMarkProvider::class]);
    $services->set('calendify.core.module.personal.http.state.feedcredentialsstate', FeedCredentialsState::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => FeedCredentialsState::class])->tag('api_platform.state_provider', ['key' => FeedCredentialsState::class]);
    $services->set('calendify.core.module.personal.http.state.programmerunprocessor', ProgrammeRunProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => ProgrammeRunProcessor::class]);
    $services->set('calendify.core.module.personal.http.state.programmerunprovider', ProgrammeRunProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => ProgrammeRunProvider::class]);

    $services->set('calendify.core.module.personal.http.state.personalstreamprovider', PersonalStreamProvider::class)->args(['$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.temporal.configuration.readlimits'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => PersonalStreamProvider::class]);
    $services->set('calendify.core.module.personal.http.state.favoritesessionsprovider', FavoriteSessionsProvider::class)->args(['$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.temporal.configuration.readlimits'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => FavoriteSessionsProvider::class]);
    $services->set('calendify.core.module.personal.http.state.programmerunexportprovider', ProgrammeRunExportProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => ProgrammeRunExportProvider::class]);
    $services->set('calendify.core.module.personal.http.state.favoritesessionsexportprovider', FavoriteSessionsExportProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => FavoriteSessionsExportProvider::class]);
    $services->set('calendify.core.module.personal.http.state.privatefeedprovider', PrivateFeedProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => PrivateFeedProvider::class]);
};

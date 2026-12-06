<?php

declare(strict_types=1);
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Module\Publishing\Http\CategoryPreconditions;
use Calendify\Core\Module\Publishing\Http\LocationPreconditions;
use Calendify\Core\Module\Publishing\Http\PersonPreconditions;
use Calendify\Core\Module\Publishing\Http\Serializer\CategoryNormalizer;
use Calendify\Core\Module\Publishing\Http\Serializer\PersonNormalizer;
use Calendify\Core\Module\Publishing\Http\Serializer\PublicationNormalizer;
use Calendify\Core\Module\Publishing\Http\State\AuthoredListProvider;
use Calendify\Core\Module\Publishing\Http\State\AuthoredPatchProcessor;
use Calendify\Core\Module\Publishing\Http\State\CategoryProcessor;
use Calendify\Core\Module\Publishing\Http\State\CategoryProvider;
use Calendify\Core\Module\Publishing\Http\State\CollectionExportProvider;
use Calendify\Core\Module\Publishing\Http\State\CreatePublicationProcessor;
use Calendify\Core\Module\Publishing\Http\State\DeletionPreviewProvider;
use Calendify\Core\Module\Publishing\Http\State\EditorialPageProvider;
use Calendify\Core\Module\Publishing\Http\State\EntryExportProvider;
use Calendify\Core\Module\Publishing\Http\State\EventRelationChoicesProvider;
use Calendify\Core\Module\Publishing\Http\State\LocationProcessor;
use Calendify\Core\Module\Publishing\Http\State\LocationProvider;
use Calendify\Core\Module\Publishing\Http\State\MainCollectionChoicesProvider;
use Calendify\Core\Module\Publishing\Http\State\MembershipChangeProcessor;
use Calendify\Core\Module\Publishing\Http\State\MembershipPageProvider;
use Calendify\Core\Module\Publishing\Http\State\MembershipProcessor;
use Calendify\Core\Module\Publishing\Http\State\PersonProcessor;
use Calendify\Core\Module\Publishing\Http\State\PersonProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationContextProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationDeletionProcessor;
use Calendify\Core\Module\Publishing\Http\State\PublicationEditingProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationProvider;
use Calendify\Core\Module\Publishing\Http\State\PublicationStateProvider;
use Calendify\Core\Module\Publishing\Http\State\PublisherEditingProvider;
use Calendify\Core\Module\Publishing\Http\State\RelatedEntriesProvider;
use Calendify\Core\Module\Publishing\Http\State\RoomProcessor;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** REST API publishing adapters and serializers. */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.publishing.http.state.authoredlistprovider', AuthoredListProvider::class)->private()->autowire()->autoconfigure()->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => AuthoredListProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.authoredpatchprocessor', AuthoredPatchProcessor::class)->private()->autowire()->autoconfigure()->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate')])->tag('api_platform.state_processor', ['key' => AuthoredPatchProcessor::class]);
    $services->set('calendify.core.module.publishing.http.categorypreconditions', CategoryPreconditions::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.core.module.publishing.http.state.createpublicationprocessor', CreatePublicationProcessor::class)->private()->autowire()->autoconfigure()->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_processor', ['key' => CreatePublicationProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.deletionpreviewprovider', DeletionPreviewProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->abstract()->autoconfigure(false);
    $services->set('calendify.core.module.publishing.http.state.eventrelationchoicesprovider', EventRelationChoicesProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => EventRelationChoicesProvider::class]);
    $services->set('calendify.core.module.publishing.http.locationpreconditions', LocationPreconditions::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.core.module.publishing.http.state.maincollectionchoicesprovider', MainCollectionChoicesProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => MainCollectionChoicesProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.membershipchangeprocessor', MembershipChangeProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate')])->tag('api_platform.state_processor', ['key' => MembershipChangeProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.membershippageprovider', MembershipPageProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => MembershipPageProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.membershipprocessor', MembershipProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate')])->tag('api_platform.state_processor', ['key' => MembershipProcessor::class]);
    $services->set('calendify.core.module.publishing.http.personpreconditions', PersonPreconditions::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')]);
    $services->set('calendify.core.module.publishing.http.state.publicationcontextprovider', PublicationContextProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->abstract()->autoconfigure(false);
    $services->set('calendify.core.module.publishing.http.state.publicationdeletionprocessor', PublicationDeletionProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api')])->tag('api_platform.state_processor', ['key' => PublicationDeletionProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.publicationprovider', PublicationProvider::class)->private()->autowire()->autoconfigure()->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api'), '$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => PublicationProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.publicationstateprovider', PublicationStateProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => PublicationStateProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.relatedentriesprovider', RelatedEntriesProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => RelatedEntriesProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.roomprocessor', RoomProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.writestate')])->tag('api_platform.state_processor', ['key' => RoomProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.entryexportprovider', EntryExportProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => EntryExportProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.collectionexportprovider', CollectionExportProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$responses' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.http.occurrenceresponses')])->tag('api_platform.state_provider', ['key' => CollectionExportProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.categoryprocessor', CategoryProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.categorypreconditions')])->tag('api_platform.state_processor', ['key' => CategoryProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.categoryprovider', CategoryProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.categorypreconditions')])->tag('api_platform.state_provider', ['key' => CategoryProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.locationprocessor', LocationProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.locationpreconditions')])->tag('api_platform.state_processor', ['key' => LocationProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.locationprovider', LocationProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.locationpreconditions')])->tag('api_platform.state_provider', ['key' => LocationProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.personprocessor', PersonProcessor::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.personpreconditions')])->tag('api_platform.state_processor', ['key' => PersonProcessor::class]);
    $services->set('calendify.core.module.publishing.http.state.personprovider', PersonProvider::class)->private()->autowire()->autoconfigure()->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext'), '$state' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.http.personpreconditions')])->tag('api_platform.state_provider', ['key' => PersonProvider::class]);
    // Kind-scoped authored adapters: providers read context/deletion previews; processors change media.
    $services->set('calendify.api.entries.context')->parent('calendify.core.module.publishing.http.state.publicationcontextprovider')->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(EntryApiInterface::class)])->tag('api_platform.state_provider');
    $services->set('calendify.api.entries.deletion_preview')->parent('calendify.core.module.publishing.http.state.deletionpreviewprovider')->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(EntryApiInterface::class)])->tag('api_platform.state_provider');
    $services->set('calendify.api.entries.media')->parent('calendify.core.module.media.http.state.mediacontextprocessor')->args(['$resource' => 'content'])->tag('api_platform.state_processor');
    $services->set('calendify.api.collections.context')->parent('calendify.core.module.publishing.http.state.publicationcontextprovider')->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CollectionApiInterface::class)])->tag('api_platform.state_provider');
    $services->set('calendify.api.collections.deletion_preview')->parent('calendify.core.module.publishing.http.state.deletionpreviewprovider')->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CollectionApiInterface::class)])->tag('api_platform.state_provider');
    $services->set('calendify.api.collections.media')->parent('calendify.core.module.media.http.state.mediacontextprocessor')->args(['$resource' => 'collection'])->tag('api_platform.state_processor');
    $services->set('calendify.core.module.publishing.http.state.publishereditingprovider', PublisherEditingProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => PublisherEditingProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.publicationeditingprovider', PublicationEditingProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => PublicationEditingProvider::class]);
    $services->set('calendify.core.module.publishing.http.state.editorialpageprovider', EditorialPageProvider::class)->args(['$context' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.http.apicontext')])->tag('api_platform.state_provider', ['key' => EditorialPageProvider::class]);
    $services
        ->set(
            'calendify.core.module.publishing.http.serializer.publicationnormalizer',
            PublicationNormalizer::class,
        )->tag('serializer.normalizer', ['priority' => 100]);
    $services
        ->set('calendify.core.module.publishing.http.serializer.categorynormalizer', CategoryNormalizer::class)
        ->tag('serializer.normalizer', ['priority' => 90]);
    $services
        ->set('calendify.core.module.publishing.http.serializer.personnormalizer', PersonNormalizer::class)->tag(
            'serializer.normalizer',
            ['priority' => 90],
        );
};

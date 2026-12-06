<?php

declare(strict_types=1);
use Calendify\Core\Api\Publishing\CategoryApiInterface;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Publishing\EditorialWorkspaceInterface;
use Calendify\Core\Api\Publishing\LocationApiInterface;
use Calendify\Core\Api\Publishing\PeopleApiInterface;
use Calendify\Core\Module\Publishing\Categories;
use Calendify\Core\Module\Publishing\Console\PublicationAudienceCommand;
use Calendify\Core\Module\Publishing\EditorialWorkspace;
use Calendify\Core\Module\Publishing\Locations;
use Calendify\Core\Module\Publishing\Membership\Memberships;
use Calendify\Core\Module\Publishing\People;
use Calendify\Core\Module\Publishing\PublicationDeletion;
use Calendify\Core\Module\Publishing\PublicationEdits;
use Calendify\Core\Orchestration\Publications;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Publications, editorial workspace, vocabularies and their console command. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services->set('calendify.core.orchestration.publications', Publications::class)->args([
        '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'),
        '$inheritanceScope' => InheritanceScope::from($config['visibility_inheritance_scope']),
        '$maxCollectionsPerPublisher' => $config['quotas']['max_collections_per_publisher'],
        '$maxMembers' => $config['quotas']['max_members_per_collection'],
        '$createPublication' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.createpublication'),
        '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'),
        '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationqueries'),
        '$publicationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationworkflow'),
        '$publicationLocations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationlocations'),
        '$membershipWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.membershipworkflow'),
        '$collectionTimeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.collectiontimequeries'),
        '$collectionDiscoveryForAnchored' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.read.collectiondiscovery.anchored.true'),
        '$mainCollectionQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.maincollectionqueries'),
        '$publisherQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.publisherqueries'),
        '$publisherAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.publisheraccess'),
        '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'),
        '$collectionPeriods' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.time.collectionperiods'),
        '$collectionTimeContext' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.time.collectiontimecontext'),
        '$eventRelationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.eventrelationworkflow'),
    ]);
    $services->set('calendify.core.module.publishing.publicationedits', PublicationEdits::class)->args([
        '$timeChanges' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationtimechanges'),
        '$fields' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationfields'),
        '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'),
        '$classificationMaintenance' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.maintenance.classificationmaintenance'),
        '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationqueries'),
        '$locationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.locationqueries'),
        '$scheduleRoomQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.scheduleroomqueries'),
        '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog'),
        '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'),
        '$publicationValidation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationvalidation'),
        '$visibilityInheritanceWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.visibilityinheritanceworkflow'),
        '$mainCollectionWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.maincollectionworkflow'),
    ]);
    $services->set('calendify.core.module.publishing.membership.memberships', Memberships::class)->args([
        '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'),
        '$inheritanceScope' => InheritanceScope::from($config['visibility_inheritance_scope']),
        '$maxMembers' => $config['quotas']['max_members_per_collection'],
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'),
        '$membershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.membershipqueries'),
        '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationqueries'),
        '$membershipAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.membershipaccess'),
        '$membershipWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.membershipworkflow'),
        '$membershipEdits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.membershipedits'),
        '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'),
    ]);
    $services->set('calendify.core.module.publishing.editorialworkspace', EditorialWorkspace::class)->args([
        '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'),
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'),
        '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'),
        '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'),
        '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationqueries'),
        '$collectionTimeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.collectiontimequeries'),
        '$publicationCategories' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationcategories'),
        '$publicationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationworkflow'),
        '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'),
        '$roleRules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.configuration.rolerules'),
        '$eventRelationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.eventrelationworkflow'),
        '$membershipPolicy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.membershippolicy'),
        '$mainCollectionChoicesReader' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.maincollectionchoicesreader'),
    ])->lazy();
    $services->set('calendify.core.module.publishing.publicationdeletion', PublicationDeletion::class)->args([
        '$inheritanceScope' => InheritanceScope::from($config['visibility_inheritance_scope']),
        '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'),
        '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'),
        '$topologyLock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.topologylock'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$deletionAccounts' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.deletion.deletionaccounts'),
        '$deletionQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.deletionqueries'),
        '$deletionReferences' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.deletion.deletionreferences'),
        '$deletionChanges' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.deletion.deletionchanges'),
        '$publicationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationworkflow'),
    ])->lazy();
    $services
        ->set('calendify.core.module.publishing.locations', Locations::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$publisherQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.publisherqueries',
            ),
            '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.actionaccess',
            ),
            '$locationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.locationqueries',
            ),
            '$storageKeys' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.persistence.connection.storagekeys',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
        ])->lazy();
    $services
        ->alias(LocationApiInterface::class, 'calendify.core.module.publishing.locations')->public();
    $services
        ->set('calendify.core.module.publishing.people', People::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$mainConsistency' => 'same_publisher' === $config['visibility_inheritance_scope'],
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$personQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.personqueries',
            ),
            '$contentPersonQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.contentpersonqueries',
            ),
            '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationqueries',
            ),
            '$publisherQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.publisherqueries',
            ),
            '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.actionaccess',
            ),
            '$publicationPeople' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationpeople',
            ),
            '$storageKeys' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.persistence.connection.storagekeys',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
        ])->lazy();
    $services->alias(PeopleApiInterface::class, 'calendify.core.module.publishing.people')->public();
    $services
        ->set('calendify.core.module.publishing.categories', Categories::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.actionaccess',
            ),
            '$categoryQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.categoryqueries',
            ),
            '$publicationCategories' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationcategories',
            ),
            '$storageKeys' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.persistence.connection.storagekeys',
            ),
            '$publisherQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.publisherqueries',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
        ])->lazy();
    $services
        ->alias(CategoryApiInterface::class, 'calendify.core.module.publishing.categories')
        ->public();
    $services
        ->set(
            'calendify.core.module.publishing.console.publicationaudiencecommand',
            PublicationAudienceCommand::class,
        )->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api')],
        );
    $services->alias(EditorialWorkspaceInterface::class, 'calendify.core.module.publishing.editorialworkspace')->public();
};

<?php

declare(strict_types=1);
use Calendify\Core\Api\Authentication;
use Calendify\Core\Api\CalendifyApi;
use Calendify\Core\Api\IdentityAccess\AccountApiInterface;
use Calendify\Core\Api\Operations;
use Calendify\Core\Api\PersonalUse\PersonalMarksInterface;
use Calendify\Core\Api\Publishing\CatalogueReaderInterface;
use Calendify\Core\Api\Publishing\CollectionApiInterface;
use Calendify\Core\Api\Publishing\DeletionApiInterface;
use Calendify\Core\Api\Publishing\EntryApiInterface;
use Calendify\Core\Api\Publishing\PublicationStateApiInterface;
use Calendify\Core\Api\Publishing\Value\Publication\PublicationKind;
use Calendify\Core\Module\Accounts\Accounts;
use Calendify\Core\Module\Personal\PersonalMarks;
use Calendify\Core\Module\Publishing\Collections;
use Calendify\Core\Module\Publishing\Entries;
use Calendify\Core\Module\Publishing\PublicationStates;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Library facade (CalendifyApi), its facets and kind-scoped publication services; parent definitions need a configurator without defaults. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    foreach (['entries' => PublicationKind::Entry, 'collections' => PublicationKind::Collection] as $resource => $kind) {
        foreach (['publications' => 'calendify.core.orchestration.publications', 'edits' => 'calendify.core.module.publishing.publicationedits', 'deletion' => 'calendify.core.module.publishing.publicationdeletion'] as $operation => $parent) {
            $services->set('calendify.core.' . $resource . '.' . $operation)->parent($parent)->arg('$expectedKind', $kind);
        }
    }
    $services->set('calendify.core.entries', Entries::class)->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.entries.publications'), '$edits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.entries.edits'), '$deletion' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.entries.deletion'), '$catalogue' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CatalogueReaderInterface::class)->nullOnInvalid()])->lazy();
    $services->set('calendify.core.collections', Collections::class)->args(['$publications' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.collections.publications'), '$edits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.collections.edits'), '$deletion' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.collections.deletion'), '$members' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.membership.memberships'), '$catalogue' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(CatalogueReaderInterface::class)->nullOnInvalid()])->lazy();
    $services->alias(DeletionApiInterface::class, 'calendify.core.module.publishing.publicationdeletion')->public();
    $services->set('calendify.core.publication_states', PublicationStates::class)->args(['$reads' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.publications'), '$edits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationedits')])->lazy();
    $services->alias(PublicationStateApiInterface::class, 'calendify.core.publication_states')->public();
    $services->set('calendify.core.accounts', Accounts::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.currentaccount'), '$accountStore' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountstore'), '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'), '$accountDisplays' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.profile.accountdisplays'), '$accountProfiles' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.profile.accountprofiles'), '$accountSettingsWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.profile.accountsettingsworkflow'), '$accountUpdates' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.profile.accountupdates'), '$managedAccounts' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.profile.managedaccounts'), '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.operationlog')])->lazy();
    $services->set('calendify.core.module.personal.personalmarks', PersonalMarks::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'), '$seriesEvaluator' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.time.seriesevaluator'), '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.time.seriesdefinitions'), '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'), '$programmeRunQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.persistence.programmerunqueries'), '$personalMarkWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.personalmarkworkflow'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'), '$ruleQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.rulequeries'), '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'), '$collectionDiscoveryForCompactForAnchored' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.read.collectiondiscovery.compact.true.anchored.true'), '$publicationReadRowsForCompact' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationreadrows.compact.true'), '$freshnessQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.freshnessqueries'), '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'), '$personalSourceQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.persistence.personalsourcequeries')])->lazy();
    $services->alias(PersonalMarksInterface::class, 'calendify.core.module.personal.personalmarks')->public();
    $resources = ['publications' => [PublicationStateApiInterface::class, 'calendify.core.publication_states', PublicationStates::class], 'collections' => [CollectionApiInterface::class, 'calendify.core.collections', Collections::class], 'entries' => [EntryApiInterface::class, 'calendify.core.entries', Entries::class], 'accounts' => [AccountApiInterface::class, 'calendify.core.accounts', Accounts::class]];
    $services->set('calendify.core.api.authentication', Authentication::class)->autowire()->lazy();
    $services->alias(Authentication::class, 'calendify.core.api.authentication')->public();
    $services->set('calendify.core.api.operations', Operations::class)->args(['$imports' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.operations.importing.imports')->nullOnInvalid()])->autowire()->lazy();
    $services->alias(Operations::class, 'calendify.core.api.operations')->public();
    $services->set('calendify.core.api', CalendifyApi::class)->args([])->autowire()->lazy();
    foreach ($resources as [$contract, $id, $implementation]) {
        $services->alias($contract, $id)->public();
    }
    $services->alias(CalendifyApi::class, 'calendify.core.api')->public();
};

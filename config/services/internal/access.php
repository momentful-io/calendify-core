<?php

declare(strict_types=1);

use Calendify\Core\Module\Access\ActionAccess;
use Calendify\Core\Module\Access\ClientAuthorities;
use Calendify\Core\Module\Access\CurrentAccount;
use Calendify\Core\Module\Access\KnownActions;
use Calendify\Core\Module\Access\Persistence\CurrentAccountQueries;
use Calendify\Core\Module\Access\Persistence\RoleGrants;
use Calendify\Core\Module\Access\Persistence\SecurityQueries;
use Calendify\Core\Module\Access\PublisherAccess;
use Calendify\Core\Module\Access\SessionAuthorities;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Private building blocks of this area; they need no configuration. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.access.actionaccess', ActionAccess::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_scope'), '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability'), '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'), '$storageKeys' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.persistence.connection.storagekeys')]);
    $services->set('calendify.core.module.access.clientauthorities', ClientAuthorities::class)->private()->autowire()->autoconfigure()->args(['$sessionAuthorities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.sessionauthorities'), '$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.securityqueries')]);
    $services->set('calendify.core.module.access.currentaccount', CurrentAccount::class)->private()->autowire()->autoconfigure()->args(['$accountQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.currentaccountqueries'), '$clientAuthorities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.clientauthorities')]);
    $services->set('calendify.core.module.access.knownactions', KnownActions::class)->private()->autowire()->autoconfigure()->args(['$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry')]);
    $services->set('calendify.core.module.access.persistence.currentaccountqueries', CurrentAccountQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection')]);
    $services->set('calendify.core.module.access.persistence.rolegrants', RoleGrants::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$roleRules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.configuration.rolerules')]);
    $services->set('calendify.core.module.access.persistence.securityqueries', SecurityQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$roleRules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.configuration.rolerules')]);
    $services->set('calendify.core.module.access.publisheraccess', PublisherAccess::class)->private()->autowire()->autoconfigure()->args(['$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants')]);
    $services->set('calendify.core.module.access.sessionauthorities', SessionAuthorities::class)->private()->autowire()->autoconfigure()->args(['$securityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.securityqueries')]);
};

<?php

declare(strict_types=1);

use Calendify\Core\Module\Operations\Persistence\DiagnosticsQueries;
use Calendify\Core\Module\Operations\Persistence\RetentionQueries;
use Calendify\Core\Module\Operations\Persistence\TimeUpgradeQueries;
use Calendify\Core\Module\Operations\ServingAdmission;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Private building blocks of this area; they need no configuration. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.operations.persistence.diagnosticsqueries', DiagnosticsQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection')]);
    $services->set('calendify.core.module.operations.persistence.retentionqueries', RetentionQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$retentionPolicy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.operations.configuration.retentionpolicy'), '$masterReferenceQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.masterreferencequeries')]);
    $services->set('calendify.core.module.operations.persistence.timeupgradequeries', TimeUpgradeQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_scope')]);
    $services->set('calendify.core.module.operations.servingadmission', ServingAdmission::class)->private()->autowire()->autoconfigure()->args(['$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard')])->lazy();
};

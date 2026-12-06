<?php

declare(strict_types=1);

use Calendify\Core\Module\Publishing\Time\PeriodBatch;
use Calendify\Core\Shared\Installation\InstallationGuard;
use Calendify\Core\Shared\Installation\Persistence\InstallationQueries;
use Calendify\Core\Shared\Installation\Persistence\SchemaHistory;
use Calendify\Core\Shared\Installation\SchemaMigrations;
use Calendify\Core\Shared\Log\OperationLog;
use Calendify\Core\Shared\Operation\OperationScope;
use Calendify\Core\Shared\Persistence\DeletionReferenceQueries;
use Calendify\Core\Shared\Persistence\Identity\StorageKeys;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Private building blocks of this area; they need no configuration. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.shared.installation.installationguard', InstallationGuard::class)->private()->autowire()->autoconfigure()->args(['$schemaMigrations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.schemamigrations'), '$installationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.persistence.installationqueries')]);
    $services->set('calendify.core.shared.installation.persistence.installationqueries', InstallationQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_scope'), '$roleRules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.configuration.rolerules')]);
    $services->set('calendify.core.shared.installation.persistence.schemahistory', SchemaHistory::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_scope')]);
    $services->set('calendify.core.shared.installation.schemamigrations', SchemaMigrations::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$schemaHistory' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.persistence.schemahistory')]);
    $services->set('calendify.core.shared.log.operationlog', OperationLog::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationLogger' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.log.jsonfilelogger'), '$retentionPolicy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api.operations.configuration.retentionpolicy')]);
    $services->set('calendify.core.shared.persistence.connection.storagekeys', StorageKeys::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection')]);
    $services->set('calendify.core.shared.persistence.deletionreferencequeries', DeletionReferenceQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection'), '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_scope')]);
    $services->set('calendify.core.operation_scope', OperationScope::class)->private();
    $services->set('calendify.core.period_batch', PeriodBatch::class)->private();
};

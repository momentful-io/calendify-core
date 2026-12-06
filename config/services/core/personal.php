<?php

declare(strict_types=1);
use Calendify\Core\Api\PersonalUse\ProgrammeRunsInterface;
use Calendify\Core\Module\Personal\ProgrammeRuns;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Programme runs. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.module.personal.programmeruns', ProgrammeRuns::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$programmeRunQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.programmerunqueries',
            ),
            '$ownershipQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.ownershipqueries',
            ),
            '$candidateChangeCapture' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.candidatechangecapture',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.currentaccount',
            ),
            '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationqueries',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
            '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.operation_availability',
            ),
            '$programmeProgress' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.programmeprogress',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
        ])->lazy();
    $services
        ->alias(ProgrammeRunsInterface::class, 'calendify.core.module.personal.programmeruns')
        ->public();
};

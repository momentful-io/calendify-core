<?php

declare(strict_types=1);
use Calendify\Core\Api\Temporal\SeriesOccurrencesInterface;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Calendar\Read\SeriesOccurrences;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Series and collection occurrence readers. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.module.calendar.read.seriesoccurrences', SeriesOccurrences::class)->args([
            '$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readlimits',
            ),
            '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.connection',
            ),
            '$seriesEvaluator' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.time.seriesevaluator',
            ),
            '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.seriesdefinitions',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.readfreshness',
            ),
            '$occurrenceCache' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.cache.occurrencecache',
            ),
            '$policies' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readpolicy',
            )->nullOnInvalid(),
        ])->lazy();
    $services
        ->set('calendify.core.module.calendar.read.calendaroccurrences', CalendarOccurrences::class)->args([
            '$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readlimits',
            ),
            '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.connection',
            ),
            '$seriesEvaluator' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.time.seriesevaluator',
            ),
            '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.seriesdefinitions',
            ),
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.time.ruleregistry',
            ),
            '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.operation_scope',
            ),
            '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.readfreshness',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$exportScopeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.exportscopequeries',
            ),
            '$occurrenceCache' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.cache.occurrencecache',
            ),
            '$searchDocumentRecovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.read.searchdocumentrecovery',
            ),
            '$candidateRecovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.candidaterecovery',
            ),
            '$indexedOccurrenceSelection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.page.indexedoccurrenceselection',
            ),
            '$fixedCalendarPreparation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.fixed.fixedcalendarpreparation',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
            '$freshnessQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.freshnessqueries',
            ),
            '$ruleQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.rulequeries',
            ),
            '$occurrenceMetadataQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.occurrencemetadataqueries',
            ),
            '$calendarMembershipsForCompact' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.calendarmemberships.compact.true',
            ),
            '$collectionPeriods' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.collectionperiods',
            ),
            '$policies' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readpolicy',
            )->nullOnInvalid(),
        ]);
    $services->alias(SeriesOccurrencesInterface::class, 'calendify.core.module.calendar.read.seriesoccurrences')->public();
};

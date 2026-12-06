<?php

declare(strict_types=1);
use Calendify\Core\Api\PersonalUse\PrivateFeedsInterface;
use Calendify\Core\Api\Temporal\Configuration\ExportPolicy;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\PublicationExportsInterface;
use Calendify\Core\Api\Temporal\Value\Window\ReadWindow;
use Calendify\Core\Module\Calendar\Export\FormatterRegistry;
use Calendify\Core\Module\Calendar\Export\PublicationExports;
use Calendify\Core\Module\Calendar\Read\CalendarOccurrences;
use Calendify\Core\Module\Personal\PrivateFeeds;
use Calendify\Core\Module\Personal\Read\PersonalOccurrences;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Calendar exports and their formatter registry (exports.enabled). */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services
        ->set('calendify.core.calendar.export.formatters', FormatterRegistry::class)
        ->private()->autoconfigure(false)->args(
            [
                \Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator(
                    'calendify.export_formatter',
                ),
            ],
        );
    $services
        ->set(
            'calendify.core.api.temporal.configuration.exportpolicy',
            ExportPolicy::class,
        )->args(
            [
                '$limits' => $config['exports']['limits'],
                '$icsPastWeeks' => $config['exports']['ics_past_weeks'],
                '$icsFutureMonths' => $config['exports']['ics_future_months'],
                '$feedPastMonths' => $config['exports']['feed_past_months'],
                '$feedItems' => $config['exports']['feed_items'],
                '$additionalFormatItems' => $config['exports']['additional_format_items'],
            ],
        );
    $services
        ->alias(
            ExportPolicy::class,
            'calendify.core.api.temporal.configuration.exportpolicy',
        )->public();
    $services
        ->set('calendify.exports.source', CalendarOccurrences::class)->args([
            '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.connection',
            ),
            '$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\inline_service(
                ReadLimits::class,
            )->args(['$maxWindowDays' => ReadWindow::MAX_DAYS]),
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
    $services
        ->set('calendify.exports.content_source', CalendarOccurrences::class)->factory(
            [
                \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.exports.source'),
                'forContent',
            ],
        );
    $services
        ->set('calendify.exports.personal_source', PersonalOccurrences::class)->args([
            '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.connection',
            ),
            '$readLimits' => \Symfony\Component\DependencyInjection\Loader\Configurator\inline_service(
                ReadLimits::class,
            )->args(['$maxWindowDays' => ReadWindow::MAX_DAYS]),
            '$seriesEvaluator' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.time.seriesevaluator',
            ),
            '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.seriesdefinitions',
            ),
            '$readDiscovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.source.personalreaddiscovery',
            ),
            '$evaluation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.evaluation.personalevaluation',
            ),
            '$prepared' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.preparation.preparedpersonalselection',
            ),
            '$recovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.candidaterecovery',
            ),
            '$operationScope' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.operation_scope',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$programmeRunQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.programmerunqueries',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.readfreshness',
            ),
            '$personalSources' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.source.personalsources',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
            '$ruleQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.rulequeries',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$collectionDiscoveryForAnchored' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.read.collectiondiscovery.anchored.true',
            ),
            '$collectionPeriods' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.collectionperiods',
            ),
            '$policies' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readpolicy',
            )->nullOnInvalid(),
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
        ]);
    $services
        ->set(
            'calendify.core.module.calendar.export.publicationexports',
            PublicationExports::class,
        )->args([
            '$formatter' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.calendar.export.formatters',
            ),
            '$source' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.exports.source',
            ),
            '$contentSource' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.exports.content_source',
            ),
            '$personalSource' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.exports.personal_source',
            ),
            '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.seriesdefinitions',
            ),
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$rules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.time.ruleregistry',
            ),
            '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.operation_availability',
            ),
            '$readPolicy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.api.temporal.configuration.readpolicy',
            ),
            '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationqueries',
            ),
            '$textQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.textqueries',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$identityQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.importing.persistence.identityqueries',
            ),
            '$calendarTexts' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.page.calendartexts',
            ),
            '$locationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.locationqueries',
            ),
            '$ruleQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.rulequeries',
            ),
            '$publicationReadRowsForCompactForIncludeModified' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationreadrows.compact.true.includemodified.true',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$publicationFilterMetadata' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.persistence.publicationfiltermetadata',
            ),
            '$publicationCategoryQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationcategoryqueries',
            ),
            '$publicationReadRowsForCompact' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationreadrows.compact.true',
            ),
            '$selectionQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.selectionqueries',
            ),
            '$titleDocumentQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.catalogue.persistence.titledocumentqueries',
            ),
            '$personalSourceQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.personalsourcequeries',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
        ])->lazy();
    $services
        ->alias(
            PublicationExportsInterface::class,
            'calendify.core.module.calendar.export.publicationexports',
        )->public();
    $services
        ->set('calendify.core.module.personal.privatefeeds', PrivateFeeds::class)->args([
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$exports' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.export.publicationexports',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$feedCredentialQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.feedcredentialqueries',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.currentaccount',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$programmeRunQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.personal.persistence.programmerunqueries',
            ),
            '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationqueries',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
            '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.persistence.rolegrants',
            ),
        ])->lazy();
    $services
        ->alias(PrivateFeedsInterface::class, 'calendify.core.module.personal.privatefeeds')
        ->public();
};

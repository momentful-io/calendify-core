<?php

declare(strict_types=1);
use Calendify\Core\Module\Personal\Evaluation\PersonalEvaluation;
use Calendify\Core\Module\Personal\Preparation\PreparedPersonalSelection;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Personal evaluation shared by exports, the personal stream reader and foreground notifications. */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.personal.evaluation.personalevaluation', PersonalEvaluation::class)->args([
        '$runEvaluation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.evaluation.runevaluation'),
        '$seriesEvaluator' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.time.seriesevaluator'),
        '$seriesDefinitions' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.time.seriesdefinitions'),
        '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.time.ruleregistry'),
        '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'),
        '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.maintenance.readfreshness'),
        '$fixedSourceContext' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.fixed.fixedsourcecontext'),
        '$fixedSourceVerification' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.fixed.fixedsourceverification'),
        '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.installation.installationguard'),
        '$ruleQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.rulequeries'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$selectionQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.persistence.selectionqueries'),
        '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'),
        '$fixedReadQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.fixed.fixedreadqueries'),
        '$publicationReadRowsForCompact' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationreadrows.compact.true'),
    ]);
    $services->set('calendify.core.module.personal.preparation.preparedpersonalselection', PreparedPersonalSelection::class)->args([
        '$readDiscovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.source.personalreaddiscovery'),
        '$providers' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.time.ruleregistry'),
        '$evaluation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.evaluation.personalevaluation'),
        '$personalSourceAdmission' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.preparation.personalsourceadmission'),
        '$indexedOccurrenceSelection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.page.indexedoccurrenceselection'),
        '$unitPreparationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.unitpreparationqueries'),
        '$personalRemainderQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.persistence.personalremainderqueries'),
        '$roleGrants' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.persistence.rolegrants'),
        '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'),
        '$occurrenceMetadataQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.occurrencemetadataqueries'),
        '$calendarMembershipsForCompact' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.calendar.persistence.calendarmemberships.compact.true'),
    ]);
};

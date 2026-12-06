<?php

declare(strict_types=1);
use Calendify\Core\Api\Exception\InvalidInput;
use Calendify\Core\Api\Host\ServingAdmissionInterface;
use Calendify\Core\Api\Operations\DataRetentionInterface;
use Calendify\Core\Api\Operations\DiagnosticsInterface;
use Calendify\Core\Api\Operations\InstallationInterface;
use Calendify\Core\Api\Operations\ModerationInspectionInterface;
use Calendify\Core\Api\Operations\ModerationInterface;
use Calendify\Core\Api\Operations\PreparationMaintenanceInterface;
use Calendify\Core\Api\Operations\SystemConfigurationInterface;
use Calendify\Core\Api\Operations\TimeDataUpgradeInterface;
use Calendify\Core\Module\Calendar\Console\FreshnessCommand;
use Calendify\Core\Module\Operations\Console\ConfigurationCommand;
use Calendify\Core\Module\Operations\Console\DataRetentionCommand;
use Calendify\Core\Module\Operations\Console\DiagnosticsCommand;
use Calendify\Core\Module\Operations\Console\LogCommand;
use Calendify\Core\Module\Operations\Console\ModerationCommand;
use Calendify\Core\Module\Operations\Console\PublicationShowCommand;
use Calendify\Core\Module\Operations\Console\SetupCommand;
use Calendify\Core\Module\Operations\Console\TimeDataCommand;
use Calendify\Core\Module\Operations\DataRetention;
use Calendify\Core\Module\Operations\Diagnostics;
use Calendify\Core\Module\Operations\Setup\Installer;
use Calendify\Core\Module\Operations\Setup\PreparationMaintenance;
use Calendify\Core\Module\Operations\Setup\TimeDataUpgrade;
use Calendify\Core\Module\Operations\SystemConfiguration;
use Calendify\Core\Module\Publishing\Moderation;
use Calendify\Core\Module\Publishing\ModerationInspection;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Installation, maintenance, configuration, moderation, retention and diagnostics. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->alias(ServingAdmissionInterface::class, 'calendify.core.module.operations.servingadmission')
        ->public();
    $inspectionPolicy = static function (array $config): array {
        $policy = \array_intersect_key($config, \array_flip(['visibility_inheritance_scope', 'provider_role_requests_enabled', 'default_locale']));
        $policy['quotas'] = \array_intersect_key($config['quotas'], \array_flip(['max_collections_per_publisher', 'max_members_per_collection']));
        $policy['retention'] = \array_intersect_key($config['retention'], \array_flip(['audit_days', 'backup_days']));
        $policy['read_policy'] = $config['read_policy'];
        $policy['read_limits'] = $config['read_limits'];
        $policy['classification_cache'] = $config['classification_cache'];
        $policy['client_credentials'] = \array_intersect_key($config['client_credentials'], \array_flip(['enabled', 'maximum_lifetime_seconds']));
        $policy['recurrence'] = \array_intersect_key($config['recurrence'], \array_flip(['frequencies', 'by_type']));
        $policy['foreground_notifications'] = \array_intersect_key($config['foreground_notifications'], \array_flip(['enabled', 'reminder_minutes']));
        $policy['foreground_notifications']['system_message_count'] = \count($config['foreground_notifications']['system_messages']);
        $policy['discovery_sections'] = [];
        foreach ($config['discovery_sections'] as $section) {
            if (!\is_array($section) || !\is_array($section['filters'] ?? [])) {
                throw new InvalidInput('discovery.invalid_section');
            }
            $policy['discovery_sections'][] = \array_intersect_key($section, \array_flip(['key', 'provider', 'enabled', 'page_size'])) + ['filter_count' => \count($section['filters'] ?? [])];
        }
        foreach (['calendar_reader', 'personal_stream_reader', 'exports', 'media', 'erasure'] as $key) {
            $policy[$key] = ['enabled' => $config[$key]['enabled']];
        }
        $accounts = \array_intersect_key($config['accounts'], \array_flip(['enabled', 'session_lifetime', 'password_recovery', 'identity_changes', 'limits']));
        $accounts['captcha'] = \array_intersect_key($config['accounts']['captcha'], \array_flip(['registration', 'password_reset', 'lifetime_seconds']));
        $accounts['registration'] = \array_intersect_key($config['accounts']['registration'], \array_flip(['enabled', 'accept_requests']));
        $social = \array_intersect_key($config['accounts']['social'], \array_flip(['enabled', 'lifetime_seconds']));
        $social['signup'] = \array_intersect_key($config['accounts']['social']['signup'], \array_flip(['enabled', 'email_policy']));
        $social['providers'] = [];
        foreach ($config['accounts']['social']['providers'] as $key => $provider) {
            $social['providers'][$key] = \array_intersect_key($provider, \array_flip(['type', 'request_email', 'signup_email_policy']));
            // Only configured presence is policy; do not resolve or retain the callback address.
            $social['providers'][$key]['api_redirect_uri'] = \null === $provider['api_redirect_uri'] ? \null : 'configured';
        }
        $accounts['social'] = $social;
        $policy['accounts'] = $accounts;

        return $policy;
    };
    $services->set('calendify.core.module.operations.systemconfiguration', SystemConfiguration::class)->args(['$core' => $inspectionPolicy($config), '$apiPolicy' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.operations.configuration.apipolicy')->nullOnInvalid()])->lazy();
    $services->alias(SystemConfigurationInterface::class, 'calendify.core.module.operations.systemconfiguration')->public();
    $services->set('calendify.core.module.operations.console.configurationcommand', ConfigurationCommand::class);
    $services->set('calendify.core.module.publishing.moderation', Moderation::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'), '$moderationWorkflow' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.moderationworkflow'), '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'), '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.operation_availability')])->lazy();
    $services->set('calendify.core.module.publishing.moderationinspection', ModerationInspection::class)->args(['$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.shared.extension.typeregistry'), '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.orchestration.transactionmanager'), '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.publicationaccess'), '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.access.actionaccess'), '$moderationReader' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.moderationreader')])->lazy();
    $services->alias(ModerationInterface::class, 'calendify.core.module.publishing.moderation')->public();
    $services->alias(ModerationInspectionInterface::class, 'calendify.core.module.publishing.moderationinspection')->public();
    $services->set('calendify.core.module.operations.console.moderationcommand', ModerationCommand::class);
    $services
        ->set('calendify.core.module.operations.console.publicationshowcommand', PublicationShowCommand::class)
        ->args(['$api' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.api')],
        );
    $services->set('calendify.core.module.operations.console.setupcommand', SetupCommand::class);
    $services->set('calendify.core.module.calendar.console.freshnesscommand', FreshnessCommand::class);
    $services->set('calendify.core.module.operations.console.timedatacommand', TimeDataCommand::class);
    $services
        ->set('calendify.core.module.operations.setup.timedataupgrade', TimeDataUpgrade::class)->args([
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
            '$schemaMigrations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.schemamigrations',
            ),
            '$timeUpgradeQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.operations.persistence.timeupgradequeries',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
            '$collectionPeriods' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.time.collectionperiods',
            ),
        ])->lazy();
    $services
        ->set('calendify.core.module.operations.setup.preparationmaintenance', PreparationMaintenance::class)->args(
            [
                '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.connection',
                ),
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
                '$maintenanceQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.operations.persistence.setup.maintenancequeries',
                ),
                '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.calendar.maintenance.readfreshness',
                ),
                '$collectionReadMetadata' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.calendar.read.collectionreadmetadata',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$freshnessQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.calendar.persistence.freshnessqueries',
                ),
                '$searchDocumentQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.publishing.persistence.searchdocumentqueries',
                ),
                '$candidateCoverage' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.calendar.cache.candidatecoverage',
                ),
                '$preparationAudit' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.operations.setup.preparationaudit',
                ),
                '$policies' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.api.temporal.configuration.readpolicy',
                )->nullOnInvalid(),
            ],
        )->lazy();
    $services
        ->set('calendify.core.module.operations.setup.installer', Installer::class)->args([
            '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.connection',
            ),
            '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
            '$schemaMigrations' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.schemamigrations',
            ),
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$readFreshness' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.calendar.maintenance.readfreshness',
            ),
            '$installationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.persistence.installationqueries',
            ),
            '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.installation.installationguard',
            ),
            '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.log.operationlog',
            ),
            '$roleRules' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.access.configuration.rolerules',
            ),
        ])->lazy();
    $services
        ->set('calendify.core.module.operations.dataretention', DataRetention::class)->args(
            [
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
                '$retentionQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.operations.persistence.retentionqueries',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$installationGuard' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.installation.installationguard',
                ),
                '$currentAccount' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.currentaccount',
                ),
                '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.actionaccess',
                ),
                '$operationLog' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.log.operationlog',
                ),
            ],
        )->lazy();
    $services
        ->alias(DataRetentionInterface::class, 'calendify.core.module.operations.dataretention')
        ->public();
    $services->set(
        'calendify.core.module.operations.console.dataretentioncommand',
        DataRetentionCommand::class,
    );
    $services
        ->set('calendify.core.module.operations.diagnostics', Diagnostics::class)->args(
            [
                '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'),
                '$logs' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.log.jsonfilelogger',
                ),
                '$servingAdmission' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.operations.servingadmission',
                ),
                '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.orchestration.transactionmanager',
                ),
                '$diagnosticsQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.operations.persistence.diagnosticsqueries',
                ),
                '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.publishing.publicationaccess',
                ),
                '$actionAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.module.access.actionaccess',
                ),
            ],
        )->lazy();
    $services
        ->alias(DiagnosticsInterface::class, 'calendify.core.module.operations.diagnostics')
        ->public();
    $services->set(
        'calendify.core.module.operations.console.diagnosticscommand',
        DiagnosticsCommand::class,
    );
    $services->set(
        'calendify.core.module.operations.console.logcommand',
        LogCommand::class,
    );
    $services->alias(InstallationInterface::class, 'calendify.core.module.operations.setup.installer')->public();
    $services->alias(PreparationMaintenanceInterface::class, 'calendify.core.module.operations.setup.preparationmaintenance')->public();
    $services->alias(TimeDataUpgradeInterface::class, 'calendify.core.module.operations.setup.timedataupgrade')->public();
};

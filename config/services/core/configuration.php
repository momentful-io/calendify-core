<?php

declare(strict_types=1);
use Calendify\Core\Api\Host\Configuration\CoreCapabilities;
use Calendify\Core\Api\Operations\Configuration\RetentionPolicy;
use Calendify\Core\Api\Publishing\Configuration\InheritanceScope;
use Calendify\Core\Api\Temporal\Configuration\ReadLimits;
use Calendify\Core\Api\Temporal\Configuration\ReadPolicy;
use Calendify\Core\Api\Temporal\Value\Preparation\ClassificationCacheMode;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Typed configuration policies built from the calendify_core configuration. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.api.temporal.configuration.readlimits', ReadLimits::class)
        ->args(
            [
                '$maxWindowDays' => $config['read_limits']['max_window_days'],
                '$defaultWindowDays' => $config['read_limits']['default_window_days'],
            ],
        );
    $services
        ->alias(
            ReadLimits::class,
            'calendify.core.api.temporal.configuration.readlimits',
        )->public();
    $services->set('calendify.core.api.publishing.configuration.inheritancescope', InheritanceScope::class)->args([$config['visibility_inheritance_scope']])->factory([
        InheritanceScope::class,
        'from',
    ]);
    $services->alias(InheritanceScope::class, 'calendify.core.api.publishing.configuration.inheritancescope')->public();
    $services->set('calendify.core.api.operations.configuration.retentionpolicy', RetentionPolicy::class)->args([
        '$auditDays' => $config['retention']['audit_days'],
        '$backupDays' => $config['retention']['backup_days'],
    ]);
    $services->alias(RetentionPolicy::class, 'calendify.core.api.operations.configuration.retentionpolicy')->public();
    $services->set('calendify.core.api.temporal.configuration.readpolicy', ReadPolicy::class)->args([$config['read_policy']])->factory([
        ReadPolicy::class,
        'fromConfiguration',
    ]);
    $services->alias(ReadPolicy::class, 'calendify.core.api.temporal.configuration.readpolicy')->public();
    $services->set('calendify.core.api.temporal.value.preparation.classificationcachemode', ClassificationCacheMode::class)->args([$config['classification_cache']])->factory([
        ClassificationCacheMode::class,
        'from',
    ]);
    $services->alias(ClassificationCacheMode::class, 'calendify.core.api.temporal.value.preparation.classificationcachemode')->public();
    $services->set('calendify.core.api.host.configuration.corecapabilities', CoreCapabilities::class)->args([
        '$directory' => $config['capabilities']['directory'],
        '$globalCollectionCreation' => $config['capabilities']['global_collection_creation'],
        '$globalCollectionManagement' => $config['capabilities']['global_collection_management'],
        '$independentContentCreation' => $config['capabilities']['independent_content_creation'],
        '$programmeStarts' => $config['capabilities']['programme_starts'],
        '$globalSubscriptions' => $config['capabilities']['global_subscriptions'],
        '$registration' => $config['capabilities']['registration'],
        '$socialLogin' => $config['capabilities']['social_login'],
        '$search' => $config['capabilities']['search'],
    ]);
    $services->alias(CoreCapabilities::class, 'calendify.core.api.host.configuration.corecapabilities')->public();
};

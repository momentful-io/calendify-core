<?php

declare(strict_types=1);
use Calendify\Core\Api\PersonalUse\ForegroundNotificationsInterface;
use Calendify\Core\Module\Personal\Read\ForegroundNotifications;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Foreground notifications (foreground_notifications.enabled). */
return static function (ContainerConfigurator $container, array $config): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services->set('calendify.core.module.personal.read.foregroundnotifications', ForegroundNotifications::class)->args(['$reminderMinutes' => $config['reminder_minutes'], '$systemMessages' => $config['system_messages'], '$clock' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.clock'), '$evaluation' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.evaluation.personalevaluation'), '$personalSources' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.source.personalsources'), '$accountStore' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.accounts.persistence.accountstore'), '$personalReadDiscovery' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.personal.source.personalreaddiscovery'), '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.module.publishing.persistence.publicationqueries')])->lazy();
    $services->alias(ForegroundNotificationsInterface::class, 'calendify.core.module.personal.read.foregroundnotifications')->public();
};

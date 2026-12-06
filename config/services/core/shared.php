<?php

declare(strict_types=1);
use Calendify\Core\Api\Host\AuditCorrelationInterface;
use Calendify\Core\Shared\Access\OperationAvailability;
use Calendify\Core\Shared\DependencyInjection\ConnectionFactory;
use Calendify\Core\Shared\Log\JsonFileLogger;
use Calendify\Core\Shared\Persistence\Connection\RequestAudit;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Operation log, operation availability, database connection, request audit and clock. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.shared.log.jsonfilelogger', JsonFileLogger::class)->args(
            [
                '$directory' => $config['operation_log']['directory'],
                '$retentionDays' => $config['retention']['audit_days'],
            ],
        );
    $services
        ->set('calendify.core.operation_availability', OperationAvailability::class)->args(
            [
                '$capabilities' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.api.host.configuration.corecapabilities',
                ),
                '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.shared.extension.typeregistry',
                ),
            ],
        );
    $services
        ->set('calendify.core.connection', ConnectionFactory::class)->args(
            [$config['database_url'], $config['database_statement_timeout_ms']],
        )->factory([ConnectionFactory::class, 'connect']);
    $services
        ->set(
            'calendify.core.shared.persistence.connection.requestaudit',
            RequestAudit::class,
        )->args(
            [
                '$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                    'calendify.core.connection',
                ),
            ],
        )->lazy();
    $services
        ->alias(
            AuditCorrelationInterface::class,
            'calendify.core.shared.persistence.connection.requestaudit',
        )->public();
    $services->set('calendify.core.clock', NativeClock::class);
};

<?php

declare(strict_types=1);
use Calendify\Core\Api\Publishing\CrawlerReaderInterface;
use Calendify\Core\Module\Catalogue\Read\CrawlerReader;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

/** Crawler reader. */
return static function (DefaultsConfigurator $services, array $config): void {
    $services
        ->set('calendify.core.module.catalogue.read.crawlerreader', CrawlerReader::class)
        ->args([
            '$types' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.shared.extension.typeregistry',
            ),
            '$mainConsistency' => 'same_publisher' === $config['visibility_inheritance_scope'],
            '$transactionManager' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.orchestration.transactionmanager',
            ),
            '$publicationQueries' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.persistence.publicationqueries',
            ),
            '$publicationAccess' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.publishing.publicationaccess',
            ),
            '$accountStore' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.persistence.accountstore',
            ),
            '$accountProfiles' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.module.accounts.profile.accountprofiles',
            ),
            '$operationAvailability' => \Symfony\Component\DependencyInjection\Loader\Configurator\service(
                'calendify.core.operation_availability',
            ),
        ])->lazy();
    $services
        ->alias(CrawlerReaderInterface::class, 'calendify.core.module.catalogue.read.crawlerreader')
        ->public();
};

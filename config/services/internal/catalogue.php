<?php

declare(strict_types=1);

use Calendify\Core\Module\Catalogue\Persistence\CatalogueQueries;
use Calendify\Core\Module\Catalogue\Persistence\NativeSearchQueries;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/** Private building blocks of this area; they need no configuration. */
return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire()->autoconfigure();
    $services->set('calendify.core.module.catalogue.persistence.cataloguequeries', CatalogueQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection')]);
    $services->set('calendify.core.module.catalogue.persistence.nativesearchqueries', NativeSearchQueries::class)->private()->autowire()->autoconfigure()->args(['$connection' => \Symfony\Component\DependencyInjection\Loader\Configurator\service('calendify.core.connection')]);
};
